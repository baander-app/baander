<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\EventListener;

use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Event\PartyJoinRequested;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyNotice;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Application\Port\PartySocketInterface;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Brings a party's live room up to date with a change that a request in this process made:
 * the room hears each new state of the party; a member taken out of it is told why, by the
 * notice for the recorded leave reason, and leaves the room, whose other sockets hear that
 * reason; and when the party ends, its members are told so, and whether an administrator ended
 * it, before the room empties. A change made where these calls do nothing, such as in a console
 * process, reaches the room through the party room reconciler instead.
 *
 * Each event arrives after its change committed, so a failure here is logged rather than thrown
 * at the request that made the change, and the reconciler repairs the room at its next tick: it
 * sends the room the party's state, sends a member who left the notice for their leave reason and
 * takes their sockets out, and sends the users in the room of an ended party the end's notice
 * before it empties the room. The room is emptied here only after the end's notices went out, or
 * when the party is gone. The reconciler reaches only users with a socket in the room; a user
 * without one learns of the change from their next read over HTTP.
 *
 * A user who joins or starts a party is told so on each of their sockets outside its room, so
 * another of their open tabs can follow the party. Requests to join are told to the people they
 * concern, on every device: the host hears of a new or withdrawn request, and the requester of the
 * host's answer. The reconciler repeats none of these notices: the user's list of parties, the
 * host's list of requests and the requester's link preview show the same over HTTP.
 */
final readonly class LivePartyRoomListener
{
    public function __construct(
        private LivePartyRoomsPortInterface $rooms,
        private PartySessionPortInterface $sessions,
        private PartyPublicIdentityPortInterface $identities,
        private PartyMemberPortInterface $members,
        private PartySocketInterface $parties,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener(event: MemberLeft::class)]
    public function onMemberLeft(MemberLeft $event): void
    {
        $sessionId = $event->getSessionId();
        $userId = $event->getUserId();
        try {
            $session = $this->sessions->findByUuid($sessionId);
            if ($session === null) {
                $this->rooms->close($sessionId);

                return;
            }

            $userPublicId = $this->identities->userPublicId($userId);
            $reason = $this->members->findByUserAndSession($userId, $sessionId)?->getLeaveReason();
            $notice = $reason === null ? null : PartyNotice::forLeave($reason, $session);
            if ($notice !== null) {
                $this->rooms->notify($userId, $session->getPublicId(), $notice->value);
            }
            $this->rooms->removeMember($sessionId, $userId, $session->getPublicId(), $userPublicId, $reason?->value);
        } catch (\Throwable $error) {
            $this->logger->error('A party member who left was not taken out of the party\'s live room; the party room reconciler takes them out.', [
                'session_id' => $sessionId->toString(),
                'user_id' => $userId->toString(),
                'exception' => $error,
            ]);
        }
    }

    #[AsEventListener(event: MemberJoined::class)]
    public function onMemberJoined(MemberJoined $event): void
    {
        $sessionId = $event->getSessionId();
        try {
            $session = $this->sessions->findByUuid($sessionId);
            if ($session !== null) {
                $this->rooms->notifyOutsideRoom($sessionId, $event->getUserId(), $session->getPublicId(), PartyNotice::Joined->value);
            }
        } catch (\Throwable $error) {
            $this->logUndelivered($sessionId, PartyNotice::Joined, $error);
        }
    }

    #[AsEventListener(event: PartySessionEnded::class)]
    public function onSessionEnded(PartySessionEnded $event): void
    {
        $sessionId = $event->getSessionId();
        try {
            $session = $this->sessions->findByUuid($sessionId);
            if ($session !== null) {
                $notice = PartyNotice::forEnd($session);
                foreach ($this->members->findMembersBySession($sessionId) as $member) {
                    if ($member->getLeaveReason() === LeaveReason::PartyEnded) {
                        $this->rooms->notify($member->getUserId(), $session->getPublicId(), $notice->value);
                    }
                }
            }
            $this->rooms->close($sessionId);
        } catch (\Throwable $error) {
            $this->logger->error('The members of a party that ended were not all told; the party room reconciler tells them and empties the room.', [
                'session_id' => $sessionId->toString(),
                'exception' => $error,
            ]);
        }
    }

    #[AsEventListener(event: PartyJoinRequested::class)]
    public function onJoinRequested(PartyJoinRequested $event): void
    {
        $this->notify($event->getSessionId(), PartyNotice::JoinRequest);
    }

    #[AsEventListener(event: PartyJoinRequestSettled::class)]
    public function onJoinRequestSettled(PartyJoinRequestSettled $event): void
    {
        $sessionId = $event->getSessionId();
        match ($event->getOutcome()) {
            JoinRequestOutcome::Cancelled => $this->notify($sessionId, PartyNotice::JoinRequestCancelled),
            JoinRequestOutcome::Admitted => $this->notify($sessionId, PartyNotice::Admitted, $event->getUserId()),
            JoinRequestOutcome::Declined => $this->notify($sessionId, PartyNotice::Declined, $event->getUserId()),
        };
    }

    #[AsEventListener(event: PartyTimelineChanged::class)]
    public function onTimelineChanged(PartyTimelineChanged $event): void
    {
        $sessionId = $event->getSessionId();
        try {
            $this->rooms->broadcastState($sessionId, fn (): Closure => $this->parties->state($sessionId));
        } catch (\Throwable $error) {
            $this->logger->error('The party state did not reach its live room; the party room reconciler sends it.', [
                'session_id' => $sessionId->toString(),
                'exception' => $error,
            ]);
        }
    }

    /**
     * Tells the user, or without one the party's host, the notice. The request has committed, so a
     * notice that cannot be sent is logged rather than thrown at the request that made it.
     */
    private function notify(Uuid $sessionId, PartyNotice $notice, ?Uuid $userId = null): void
    {
        try {
            $session = $this->sessions->findByUuid($sessionId);
            $recipient = $userId ?? $session?->getHostUserId();
            if ($session !== null && $recipient !== null) {
                $this->rooms->notify($recipient, $session->getPublicId(), $notice->value);
            }
        } catch (\Throwable $error) {
            $this->logUndelivered($sessionId, $notice, $error);
        }
    }

    private function logUndelivered(Uuid $sessionId, PartyNotice $notice, \Throwable $error): void
    {
        $this->logger->error('A party notice did not reach its user.', [
            'session_id' => $sessionId->toString(),
            'notice' => $notice->value,
            'exception' => $error,
        ]);
    }
}

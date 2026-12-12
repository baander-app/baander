<?php

declare(strict_types=1);

namespace App\Party\Infrastructure\EventListener;

use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyNotice;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Application\Port\PartySocketInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Brings a party's live room up to date with a change that a request in this process made:
 * the room hears each new state of the party, a member taken out of it is told why, by the
 * notice for the recorded leave reason, and leaves the room, and when the party ends its
 * members are told so before the room empties. A change made where these calls do nothing, such as
 * in a console process, reaches the room through the party room reconciler instead.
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
            $session = $this->sessions->findByUuid($sessionId) ?? throw new NotFoundException('Party session not found.');
            $userPublicId = $this->identities->userPublicId($userId);
            $reason = $this->members->findByUserAndSession($userId, $sessionId)?->getLeaveReason();
        } catch (\Throwable $error) {
            $this->rooms->close($sessionId);
            throw $error;
        }

        $notice = $reason === null ? null : PartyNotice::forLeave($reason);
        if ($notice !== null) {
            $this->rooms->notify($userId, $session->getPublicId(), $notice->value);
        }
        $this->rooms->removeMember($sessionId, $userId, $session->getPublicId(), $userPublicId);
    }

    #[AsEventListener(event: PartySessionEnded::class)]
    public function onSessionEnded(PartySessionEnded $event): void
    {
        $sessionId = $event->getSessionId();
        try {
            $session = $this->sessions->findByUuid($sessionId);
            if ($session === null) {
                return;
            }
            foreach ($this->members->findMembersBySession($sessionId) as $member) {
                if ($member->getLeaveReason() === LeaveReason::PartyEnded) {
                    $this->rooms->notify($member->getUserId(), $session->getPublicId(), PartyNotice::PartyEnded->value);
                }
            }
        } finally {
            $this->rooms->close($sessionId);
        }
    }

    /**
     * The change has committed, so a state that cannot be read is logged rather than thrown at
     * the request that made the change; the reconciler sends the room that revision.
     */
    #[AsEventListener(event: PartyTimelineChanged::class)]
    public function onTimelineChanged(PartyTimelineChanged $event): void
    {
        $sessionId = $event->getSessionId();
        try {
            $this->rooms->broadcastState($sessionId, fn (): array => $this->parties->state($sessionId));
        } catch (\Throwable $error) {
            $this->logger->error('The party state did not reach its live room; the party room reconciler sends it.', [
                'session_id' => $sessionId->toString(),
                'exception' => $error,
            ]);
        }
    }
}

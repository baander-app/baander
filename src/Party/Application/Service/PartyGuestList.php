<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Model\PartyBar;
use App\Party\Domain\Model\PartyJoinRequest;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyBarRepositoryInterface;
use App\Party\Domain\Repository\PartyJoinRequestRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomMemberRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Who may come into a party besides its live members: invitations, bars and requests to join, and
 * for a party in a party room the people the room remembers. Every change here runs inside a turn
 * on the party, under its row lock.
 *
 * An invitation to a room's party puts the person on the room's list, so they join its later
 * parties without one; a host's or an administrator's removal, and a revoke, take them off it,
 * and a decline does not.
 *
 * A user a host names is locked FOR KEY SHARE after the party's row and before any of these rows
 * is written. A deletion of the user in progress is waited for and answered as an unknown user,
 * where the insert would otherwise fail on its foreign key, and FOR KEY SHARE does not conflict
 * with the FOR NO KEY UPDATE that Auth's disable and delete hold while they take the user out of
 * their party.
 */
final readonly class PartyGuestList
{
    /**
     * How many invitations a party holds at most, those of its members and the declined ones
     * included. It bounds the stored rows, not how often a host invites the same people.
     */
    public const int MAX_INVITATIONS = 200;

    public function __construct(
        private PartyInvitationPortInterface $invitations,
        private PartyBarRepositoryInterface $bars,
        private PartyJoinRequestRepositoryInterface $requests,
        private PartyUserLockPortInterface $userLocks,
        private PartyPublicIdentityPortInterface $identities,
        private EventDispatcherInterface $events,
        private PartyRoomMemberRepositoryInterface $roomMembers,
    ) {
    }

    /**
     * Whether the user comes in without asking: the party's room remembers them, or they hold an
     * invitation to the party.
     */
    public function isExpected(SyncedPartySession $session, Uuid $userId): bool
    {
        return $this->isRemembered($session, $userId)
            || $this->invitationOf($userId, $session->getId()) !== null;
    }

    /** Whether the party is in a party room that remembers the user. */
    public function isRemembered(SyncedPartySession $session, Uuid $userId): bool
    {
        $roomId = $session->getRoomId();

        return $roomId !== null && $this->roomMembers->remembers($roomId, $userId);
    }

    /** The standing of the user's invitation to the party; null for a user who holds none. */
    public function invitationOf(Uuid $userId, Uuid $sessionId): ?InvitationStanding
    {
        return $this->invitations->standing($userId, $sessionId);
    }

    /**
     * The user a host named, with their row locked FOR KEY SHARE until the turn commits.
     *
     * @throws NotFoundException when no user has the public ID, or their account was deleted meanwhile
     */
    public function named(PublicId $publicId): Uuid
    {
        $userId = $this->identities->userId($publicId);

        return $this->userLocks->holdForReference($userId) ? $userId : throw new NotFoundException('User not found.');
    }

    public function barOf(Uuid $userId, Uuid $sessionId): ?PartyBar
    {
        return $this->bars->findByUserAndSession($userId, $sessionId);
    }

    /** The user's request to join that is pending at the instant; a lapsed one is deleted. */
    public function pendingRequest(Uuid $userId, Uuid $sessionId, DateTimeImmutable $now): ?PartyJoinRequest
    {
        $request = $this->requests->findByUserAndSession($userId, $sessionId);
        if ($request === null || $request->isPendingAt($now)) {
            return $request;
        }

        $this->requests->delete($request);

        return null;
    }

    /**
     * Invites the user on the host's word. A bar the host set is lifted, an administrator's
     * removal is final, and a pending request to join is settled as admitted. A new invitation to
     * a running party, also one after a decline, goes to the outbox in this transaction, for the
     * user's notification. The limit on a party's invitations refuses only a user who neither
     * holds one nor asked to join.
     *
     * @return list<object> the events to dispatch once the turn commits
     *
     * @throws PartyRefusedException when an administrator removed the user from the party, or it holds as many
     *                               invitations as it may
     */
    public function invite(PartyTimeline $timeline, Uuid $userId, DateTimeImmutable $now): array
    {
        $session = $timeline->session();
        $sessionId = $session->getId();

        $bar = $this->bars->findByUserAndSession($userId, $sessionId);
        if ($bar !== null && !$bar->isLiftedByHostInvitation()) {
            throw new PartyRefusedException(PartyRefusal::InviteeRemovedByAdministrator);
        }
        if ($bar !== null) {
            $this->bars->delete($bar);
        }

        $request = $this->pendingRequest($userId, $sessionId, $now);
        if ($request !== null) {
            $this->requests->delete($request);
        } elseif (
            $this->invitationOf($userId, $sessionId) === null
            && $this->invitations->countBySession($sessionId) >= self::MAX_INVITATIONS
        ) {
            throw new PartyRefusedException(PartyRefusal::InvitationsFull);
        }

        $roomId = $session->getRoomId();
        if ($roomId !== null) {
            $this->roomMembers->remember($roomId, $userId, $now);
        }

        if ($this->invitations->invite($userId, $sessionId) && $session->isActive()) {
            $host = $session->getHostUserId();
            $this->events->dispatch(new PartyInvitationIssued(
                sessionId: $sessionId,
                sessionPublicId: $session->getPublicId(),
                userId: $userId,
                kind: $session->getKind(),
                hostName: $host === null ? null : $this->identities->userName($host),
                admitted: $request !== null,
            ));
        }

        return $request === null ? [] : [new PartyJoinRequestSettled($sessionId, $userId, JoinRequestOutcome::Admitted)];
    }

    /**
     * Records that the user declined their invitation, unless the party has ended or they take
     * live part in it. They stay invited, and on the list of the party's room.
     */
    public function declineInvitation(PartyTimeline $timeline, Uuid $userId, DateTimeImmutable $now): void
    {
        $session = $timeline->session();
        if ($session->isActive() && $timeline->member($userId)?->isLive() !== true) {
            $this->invitations->decline($userId, $session->getId(), $now);
        }
    }

    /** A user who joins takes back that they declined their invitation. */
    public function reopenInvitation(Uuid $userId, Uuid $sessionId): void
    {
        $this->invitations->reopen($userId, $sessionId);
    }

    /**
     * Takes the user out of the party: their invitation is withdrawn, the party's room forgets
     * them, and a member's participation ends as a removal, with a bar that keeps them out. A
     * user who is not a member keeps no bar, so they may ask to join again.
     *
     * @return bool whether the user was a member
     */
    public function remove(PartyTimeline $timeline, Uuid $userId, BarSource $source, DateTimeImmutable $now): bool
    {
        $session = $timeline->session();
        $sessionId = $session->getId();
        $this->invitations->revoke($userId, $sessionId);
        $roomId = $session->getRoomId();
        if ($roomId !== null) {
            $this->roomMembers->forget($roomId, $userId);
        }
        $reason = $source === BarSource::RemovedByAdministrator ? LeaveReason::RemovedByAdministrator : LeaveReason::Removed;
        if (!$timeline->leave($userId, $reason, $now)) {
            return false;
        }

        $this->bar($userId, $sessionId, $source, $now);

        return true;
    }

    /** Bars the user with the source; an administrator's bar is never replaced by a host's. */
    public function bar(Uuid $userId, Uuid $sessionId, BarSource $source, DateTimeImmutable $now): void
    {
        $bar = $this->bars->findByUserAndSession($userId, $sessionId);
        if ($bar !== null && ($bar->getSource() === $source || !$bar->isLiftedByHostInvitation())) {
            return;
        }
        if ($bar !== null) {
            $this->bars->delete($bar);
        }

        $this->bars->save(PartyBar::impose($userId, $sessionId, $source, $now));
    }

    /** Settles the request as declined: it is deleted, and a bar keeps the user from asking again. */
    public function decline(PartyJoinRequest $request, DateTimeImmutable $now): PartyJoinRequestSettled
    {
        $this->requests->delete($request);
        $this->bar($request->getUserId(), $request->getSessionId(), BarSource::DeclinedByHost, $now);

        return new PartyJoinRequestSettled($request->getSessionId(), $request->getUserId(), JoinRequestOutcome::Declined);
    }
}

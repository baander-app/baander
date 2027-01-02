<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Party\Domain\Repository\SyncedPartySessionRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Application\Port\AccountDeletionCascadeLockInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Takes a deleted or disabled account out of the party it takes part in, as a leave with the
 * reason "account deleted" or "access ended". The leave is a turn on the party timeline, so the
 * host role passes and the tail rule applies as after any leave, and no bar follows.
 *
 * The turn runs inside Auth's transaction and locks the party's row after Auth locked the user's
 * row FOR NO KEY UPDATE. A party turn holding a party's row never waits on that user lock: it
 * reads hosting eligibility (the guest marker and the user's settings) with plain reads, and the
 * only user row lock it takes while it holds the party's row is FOR KEY SHARE, before it stores a
 * row that refers to a user, which FOR NO KEY UPDATE does not block. A join or a start locks the
 * joining user's row FOR SHARE before the party's row, the same order as here, so it either
 * commits before Auth's lock is granted, and the lookup below finds its participation, or waits
 * for Auth's commit and then refuses the disabled or deleted account. A user is live in one party
 * at most (uniq_party_participants_live).
 *
 * The leave is part of the first transaction of a deletion. The last one locks the user's party rooms in ID order, then every party with a row that refers to
 * the user, the rooms' parties among them, in ID order, then the rows of other contexts that the
 * user row's DELETE cascades to (every AccountDeletionCascadeLockInterface: the user's plays, loves and
 * ratings; the user's recommendations; the user's transcode runtime rows and disc menu sessions,
 * sessions and jobs), before it writes anything. Those rows come after the parties because a transcode start locks its party
 * before them, and before the writes because deleting the rooms' ended parties sets the party
 * columns of transcode sessions and jobs to null. It deletes the rooms, as their owner's deletion
 * of them: the rooms' ended parties go, and a party running in one plays on without it. It then
 * takes the user out of their live party, and clears the user from the items they added and the
 * parties they host, so the user row's ON DELETE SET NULL actions find no party row to update. A
 * turn on one of these parties waits for the deletion at the party's row, and the ended-party purge
 * passes the locked parties over, so neither holds a row the deletion's cascades reach while it
 * waits on the deletion. A start in one of the rooms locks the owner's row FOR SHARE first, so it
 * does not run beside this, and a turn's FOR KEY SHARE on a room's row, taken to remember an
 * invitee, passes the room's FOR NO KEY UPDATE.
 */
final readonly class PartyAccountDeparture implements AccountDepartureParticipantInterface
{
    /** @param iterable<AccountDeletionCascadeLockInterface> $cascades */
    public function __construct(
        private SyncedPartySessionRepositoryInterface $sessions,
        private PartyItemRepositoryInterface $items,
        private PartyTimelines $timelines,
        private PartyRoomRepositoryInterface $rooms,
        #[AutowireIterator(AccountDeletionCascadeLockInterface::class)]
        private iterable $cascades,
    ) {
    }

    public function depart(Uuid $userId, AccountDepartureReason $reason): void
    {
        match ($reason) {
            AccountDepartureReason::DeletionBegan => $this->leave($userId, LeaveReason::AccountDeleted),
            AccountDepartureReason::AccountDeleted => $this->deleteAccount($userId),
            AccountDepartureReason::AccessEnded => $this->leave($userId, LeaveReason::AccessEnded),
        };
    }

    private function deleteAccount(Uuid $userId): void
    {
        $rooms = $this->lockRoomsOf($userId);
        $this->sessions->lockPartiesOf($userId);
        foreach ($this->cascades as $cascade) {
            $cascade->lockFor($userId);
        }
        foreach ($rooms as $room) {
            $this->rooms->delete($room);
        }
        $this->leave($userId, LeaveReason::AccountDeleted);
        $this->items->clearAdder($userId);
        $this->sessions->clearHost($userId);
    }

    /** @return list<PartyRoom> the user's party rooms, locked in ID order */
    private function lockRoomsOf(Uuid $userId): array
    {
        $rooms = $this->rooms->findByOwner($userId);
        usort($rooms, static fn (PartyRoom $one, PartyRoom $other): int => strcmp($one->getId()->toString(), $other->getId()->toString()));
        $locked = [];
        foreach ($rooms as $room) {
            $room = $this->rooms->lock($room->getId());
            if ($room !== null) {
                $locked[] = $room;
            }
        }

        return $locked;
    }

    private function leave(Uuid $userId, LeaveReason $reason): void
    {
        foreach ($this->sessions->findActiveSessionsForMember($userId) as $session) {
            try {
                $this->timelines->takeWithinTransaction(
                    $session->getId(),
                    static fn (PartyTimeline $timeline, DateTimeImmutable $now): bool => $timeline->leave($userId, $reason, $now),
                );
            } catch (PartyNotFoundException) {
                // Deleted since the lookup: there is no party left to leave.
            }
        }
    }
}

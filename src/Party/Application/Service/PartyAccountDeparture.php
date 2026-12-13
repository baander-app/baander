<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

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
 * at most (uniq_party_participants_live), so one party row is locked.
 *
 * A deleted account's party rooms go first, each as its owner's deletion of it: the room's row,
 * then its parties' rows, then the rooms' ended parties and the rooms themselves are deleted, and
 * a party running in one plays on without it. A start in one of the rooms locks the owner's row
 * FOR SHARE first, so it does not run beside this. A party turn that holds a room party's row
 * takes only FOR KEY SHARE on the room's row, which the room's FOR NO KEY UPDATE lets through, so
 * it commits and the deletion then locks that party. The user's own live party is locked after,
 * as before; when it is one of the rooms' parties, this transaction already holds it.
 */
final readonly class PartyAccountDeparture implements AccountDepartureParticipantInterface
{
    public function __construct(
        private PartySessionPortInterface $sessions,
        private PartyTimelines $timelines,
        private PartyRoomRepositoryInterface $rooms,
    ) {
    }

    public function depart(Uuid $userId, AccountDepartureReason $reason): void
    {
        $leaveReason = match ($reason) {
            AccountDepartureReason::AccountDeleted => LeaveReason::AccountDeleted,
            AccountDepartureReason::AccessEnded => LeaveReason::AccessEnded,
        };
        if ($reason === AccountDepartureReason::AccountDeleted) {
            $this->deleteRoomsOf($userId);
        }

        foreach ($this->sessions->findActiveSessionsForMember($userId) as $session) {
            try {
                $this->timelines->takeWithinTransaction(
                    $session->getId(),
                    static fn (PartyTimeline $timeline, DateTimeImmutable $now): bool => $timeline->leave($userId, $leaveReason, $now),
                );
            } catch (PartyNotFoundException) {
                // Deleted since the lookup: there is no party left to leave.
            }
        }
    }

    private function deleteRoomsOf(Uuid $userId): void
    {
        foreach ($this->rooms->findByOwner($userId) as $room) {
            $locked = $this->rooms->lock($room->getId());
            if ($locked !== null) {
                $this->rooms->delete($locked);
            }
        }
    }
}

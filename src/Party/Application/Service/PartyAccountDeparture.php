<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Port\PartySessionPortInterface;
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
 * only user row lock a party change takes is FOR KEY SHARE, for the foreign key of a row it
 * inserts, which FOR NO KEY UPDATE does not block. A user is live in one party at most
 * (uniq_party_participants_live), so one party row is locked.
 */
final readonly class PartyAccountDeparture implements AccountDepartureParticipantInterface
{
    public function __construct(
        private PartySessionPortInterface $sessions,
        private PartyTimelines $timelines,
    ) {
    }

    public function depart(Uuid $userId, AccountDepartureReason $reason): void
    {
        $leaveReason = match ($reason) {
            AccountDepartureReason::AccountDeleted => LeaveReason::AccountDeleted,
            AccountDepartureReason::AccessEnded => LeaveReason::AccessEnded,
        };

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
}

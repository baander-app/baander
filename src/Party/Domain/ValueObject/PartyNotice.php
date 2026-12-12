<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/** What a user is told about their own place in a party, as the `notice` of a `party.notice` message. */
enum PartyNotice: string
{
    case Removed = 'removed';
    case RemovedByAdministrator = 'removed_by_administrator';
    case AccessEnded = 'access_ended';
    case PartyEnded = 'party_ended';

    /**
     * The notice for a participation that ended for the reason. A member who left needs none,
     * and a deleted account's sockets close with it.
     */
    public static function forLeave(LeaveReason $reason): ?self
    {
        return match ($reason) {
            LeaveReason::Left, LeaveReason::AccountDeleted => null,
            LeaveReason::Removed => self::Removed,
            LeaveReason::RemovedByAdministrator => self::RemovedByAdministrator,
            LeaveReason::AccessEnded => self::AccessEnded,
            LeaveReason::PartyEnded => self::PartyEnded,
        };
    }
}

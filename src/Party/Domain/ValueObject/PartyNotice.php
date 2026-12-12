<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * What a user is told about their own place in a party, as the `notice` of a `party.notice`
 * message, and what a host is told about requests to join their party.
 */
enum PartyNotice: string
{
    case Removed = 'removed';
    case RemovedByAdministrator = 'removed_by_administrator';
    case AccessEnded = 'access_ended';
    case PartyEnded = 'party_ended';
    /** To the host: a user asked to join. */
    case JoinRequest = 'join_request';
    /** To the host: a user withdrew their request to join. */
    case JoinRequestCancelled = 'join_request_cancelled';
    /** To the requester: the host let them in, so they may join now. */
    case Admitted = 'admitted';
    /** To the requester: the host turned their request down. */
    case Declined = 'declined';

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

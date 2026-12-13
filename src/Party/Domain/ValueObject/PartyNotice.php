<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * What a user is told about their own place in a party, as the `notice` of a `party.notice`
 * message, and what a host is told about requests to join their party.
 */
enum PartyNotice: string
{
    /**
     * To every socket of the user: they left the party themselves, so a tab that still shows it
     * forgets it.
     */
    case Left = 'left';
    case Removed = 'removed';
    case RemovedByAdministrator = 'removed_by_administrator';
    case AccessEnded = 'access_ended';
    case PartyEnded = 'party_ended';
    /**
     * To the user's sockets outside the party's room: they joined or started the party, so a tab
     * that shows no party can follow it.
     */
    case Joined = 'joined';
    /** To the host: a user asked to join. */
    case JoinRequest = 'join_request';
    /** To the host: a user withdrew their request to join. */
    case JoinRequestCancelled = 'join_request_cancelled';
    /** To the requester: the host let them in, so they may join now. */
    case Admitted = 'admitted';
    /** To the requester: the host turned their request down. */
    case Declined = 'declined';

    /**
     * The notice for a participation that ended for the reason. A deleted account needs none: its
     * sockets close with it.
     */
    public static function forLeave(LeaveReason $reason): ?self
    {
        return match ($reason) {
            LeaveReason::AccountDeleted => null,
            LeaveReason::Left => self::Left,
            LeaveReason::Removed => self::Removed,
            LeaveReason::RemovedByAdministrator => self::RemovedByAdministrator,
            LeaveReason::AccessEnded => self::AccessEnded,
            LeaveReason::PartyEnded => self::PartyEnded,
        };
    }
}

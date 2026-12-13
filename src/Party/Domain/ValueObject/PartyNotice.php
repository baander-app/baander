<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

use App\Party\Domain\Model\SyncedPartySession;

/**
 * What a user is told about their own place in a party, as the `notice` of a `party.notice`
 * message, and what a host is told about requests to join their party. A notice that an
 * administrator acted never names the administrator.
 */
enum PartyNotice: string
{
    /**
     * To every socket of the user: they left the party themselves, so a tab that still shows it
     * forgets it.
     */
    case Left = 'left';
    /** To every socket of the user: the host removed them. */
    case Removed = 'removed';
    /** To every socket of the user: an administrator removed them. */
    case RemovedByAdministrator = 'removed_by_administrator';
    /** To every socket of the user: their account was disabled. */
    case AccessEnded = 'access_ended';
    /** To every member the end took out: the host ended the party, or it ended on its own. */
    case PartyEnded = 'party_ended';
    /** To every member the end took out: an administrator ended the party. */
    case PartyEndedByAdministrator = 'party_ended_by_administrator';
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
     * The notice for a participation in the party that ended for the reason. A deleted account
     * needs none: its sockets close with it.
     */
    public static function forLeave(LeaveReason $reason, SyncedPartySession $party): ?self
    {
        return match ($reason) {
            LeaveReason::AccountDeleted => null,
            LeaveReason::Left => self::Left,
            LeaveReason::Removed => self::Removed,
            LeaveReason::RemovedByAdministrator => self::RemovedByAdministrator,
            LeaveReason::AccessEnded => self::AccessEnded,
            LeaveReason::PartyEnded => self::forEnd($party),
        };
    }

    /** The notice for the members the party's end took out, by who the party records ended it. */
    public static function forEnd(SyncedPartySession $party): self
    {
        return $party->wasEndedByAdministrator() ? self::PartyEndedByAdministrator : self::PartyEnded;
    }
}

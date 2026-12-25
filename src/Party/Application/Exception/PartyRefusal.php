<?php

declare(strict_types=1);

namespace App\Party\Application\Exception;

use App\Party\Domain\ValueObject\BarSource;

/**
 * Every reason a party refuses to start, admit, keep playing for a user or take another item.
 * The value is the stable code clients read: the HTTP error body carries it as
 * `details.reason`, and the WebSocket `error` message as `reason`.
 */
enum PartyRefusal: string
{
    case Ended = 'party_ended';
    case Full = 'party_full';
    case Declined = 'party_join_declined';
    case RemovedByHost = 'party_removed_by_host';
    case RemovedByAdministrator = 'party_removed_by_administrator';
    case SwitchedOff = 'parties_switched_off';
    case ConcurrentLimit = 'party_concurrent_limit';
    case NoStreamFree = 'party_no_stream_free';
    case MayNotHost = 'party_may_not_host';
    case QueueFull = 'party_queue_full';
    case InAnotherParty = 'party_in_another_party';
    case NotInvited = 'party_not_invited';
    case InviteeRemovedByAdministrator = 'party_invitee_removed_by_administrator';
    case RoomBusy = 'party_room_busy';
    case InvitationsFull = 'party_invitations_full';
    case InviteeJoined = 'party_invitee_joined';

    /** The refusal a user who holds a bar of this source gets when they join or ask to join. */
    public static function forBar(BarSource $source): self
    {
        return match ($source) {
            BarSource::DeclinedByHost => self::Declined,
            BarSource::RemovedByHost => self::RemovedByHost,
            BarSource::RemovedByAdministrator => self::RemovedByAdministrator,
        };
    }
}

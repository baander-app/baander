<?php

declare(strict_types=1);

namespace App\Party\Application\Exception;

use App\Shared\Application\Exception\ConflictException;
use Throwable;

/**
 * A party refused to start, admit or keep playing for the user. The message says what happened
 * and what to do next; `details.reason` carries the refusal's code, which HTTP answers with 409
 * and the WebSocket controller copies into its `error` message.
 */
final class PartyRefusedException extends ConflictException
{
    /** @param ?string $message replaces the refusal's message, which addresses the caller, when it concerns someone else */
    public function __construct(public readonly PartyRefusal $refusal, ?Throwable $previous = null, ?string $message = null)
    {
        parent::__construct($message ?? self::message($refusal), ['reason' => $refusal->value], $previous);
    }

    private static function message(PartyRefusal $refusal): string
    {
        return match ($refusal) {
            PartyRefusal::Ended => 'The party has ended. Ask its host to start a new one.',
            PartyRefusal::Full => 'The party is full. Try again when someone leaves.',
            PartyRefusal::Declined => 'The host declined your request to join. Ask the host to invite you.',
            PartyRefusal::RemovedByHost => 'The host removed you from the party. Ask the host to invite you again.',
            PartyRefusal::RemovedByAdministrator => 'An administrator removed you from the party. Ask an administrator before joining again.',
            PartyRefusal::SwitchedOff => 'Parties are switched off on this server. Ask an administrator to switch them on.',
            PartyRefusal::ConcurrentLimit => 'As many parties as this server allows are running. Try again when one ends.',
            PartyRefusal::NoStreamFree => 'No stream is free for this party. Try again when another member stops playing.',
            PartyRefusal::MayNotHost => 'You may not host parties. Ask an administrator for permission, or join a party someone else hosts.',
            PartyRefusal::QueueFull => 'The party\'s queue is full. Ask the host to remove items before you add more.',
            PartyRefusal::InAnotherParty => 'You are in another party. Leave it first, then try again.',
            PartyRefusal::NotInvited => 'You are not invited to this party. Ask to join, and the host can let you in.',
            PartyRefusal::InviteeRemovedByAdministrator => 'An administrator removed this user from the party, so a host cannot invite them back. Ask an administrator.',
            PartyRefusal::RoomBusy => 'A party is running in this room. Join it, or start the next one when it ends.',
            PartyRefusal::InvitationsFull => 'The party holds as many invitations as it can. Withdraw one, then invite again.',
            PartyRefusal::InviteeJoined => 'They have joined the party, so their invitation stays. Remove them from its members instead.',
        };
    }
}

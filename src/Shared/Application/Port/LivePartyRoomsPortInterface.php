<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Closure;

/**
 * Keeps a party's live WebSocket room in step with the party's membership, so the room
 * holds members' sockets only, sends the room each new state of the party, and tells a
 * user what happened to their own place in a party. The live room belongs to one party; a
 * party room, in which an owner starts parties one after another, is the Party context's
 * PartyRoom.
 *
 * Sockets live in the running web server, so the calls act only inside one of its
 * HTTP workers. Anywhere else (a console command, a Messenger worker, a test kernel)
 * there is no room to change or send to, and they do nothing; the party room
 * reconciler in HTTP worker 0 brings the rooms up to date with what such a process
 * changed.
 */
interface LivePartyRoomsPortInterface
{
    /**
     * Removes every socket of the user from the party's room, then sends the sockets
     * left in it one `party.member_event` leave event, whose `reason` is the leave reason
     * the user's participation recorded, or null when none is recorded. The reason names
     * who acted only by role, such as `removed_by_administrator`.
     */
    public function removeMember(Uuid $sessionId, Uuid $userId, PublicId $sessionPublicId, PublicId $userPublicId, ?string $reason): void;

    /** Removes every socket from the party's room. */
    public function close(Uuid $sessionId): void;

    /**
     * Sends every socket in the party's room one `party.state` message, the one for the socket's
     * user. The party is read only when the room holds a socket, so a party nobody follows live
     * costs no read, and once however many users the room holds.
     *
     * @param Closure(): (Closure(Uuid): array<string, mixed>) $state reads the party and answers the `party.state` message for a user, whose `party` carries the revision
     */
    public function broadcastState(Uuid $sessionId, Closure $state): void;

    /**
     * Sends every socket of the user, in the party's room or not, one `party.notice` message
     * with the party's public ID as `sessionId` and what the user is told as `notice`.
     */
    public function notify(Uuid $userId, PublicId $sessionPublicId, string $notice): void;

    /**
     * Sends every socket of the user that is not in the party's room the `party.notice` message
     * notify() sends. A socket in the room follows the party already.
     */
    public function notifyOutsideRoom(Uuid $sessionId, Uuid $userId, PublicId $sessionPublicId, string $notice): void;

    /**
     * The users with at least one socket in a party's room, each once, by the party's ID.
     *
     * @return array<string, list<Uuid>>
     */
    public function occupants(): array;
}

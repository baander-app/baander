<?php

declare(strict_types=1);

namespace App\Shared\Interface\WebSocket;

use App\Shared\Infrastructure\Swoole\WebSocketRooms;

/**
 * Names the WebSocket broadcast rooms and decides who may join them. The names
 * themselves come from WebSocketRooms, which SwooleLivePartyRooms shares.
 *
 * Rooms in use:
 *
 * | Room | Joined by | Left by | Broadcasts |
 * |------|-----------|---------|------------|
 * | `party:{sessionUuid}` | `party.join`, which names the party by public ID; the controller resolves it to the session UUID and joins the room after JoinPartySessionCommand accepts the user as a member | every socket of a member who leaves the party (`party.leave` or `POST /api/party/sessions/{publicId}/leave`), whose invitation the host revokes, or whose participation the party room reconciler finds ended; every socket when the party ends; one socket with `room.leave` or when it closes | `party.member_event` join from WebSocketController, leave from SwooleLivePartyRooms; `party.state` from SwooleLivePartyRooms after each change of the party timeline |
 *
 * Everything else goes to individual connections and needs no room:
 * WebSocketPusher::pushToConnection() for replies and pushes, WebSocketPusher::push() for a
 * user's `party.notice`, LiveFrameSender for `live.*` frames.
 * A room's members receive its broadcasts, so a client never joins one by name with
 * `room.join`: a party room only through `party.join`, and no other room exists.
 * A new room kind gets its join rule here.
 */
final class WebSocketRoomPolicy
{
    public static function partyRoom(string $sessionId): string
    {
        return WebSocketRooms::party($sessionId);
    }

    /**
     * Why a client may not join the room with `room.join`, as the error's reason and message. No
     * room accepts it.
     *
     * @return array{WebSocketErrorReason, string}
     */
    public static function clientJoinRefusal(string $room): array
    {
        if (str_starts_with($room, WebSocketRooms::PARTY_PREFIX)) {
            return [WebSocketErrorReason::PartyRoomRequiresPartyJoin, 'Party rooms are joined with party.join'];
        }

        return [WebSocketErrorReason::UnknownRoom, 'Unknown room'];
    }
}

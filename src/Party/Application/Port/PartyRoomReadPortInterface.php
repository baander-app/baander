<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyRoomMemberView;
use App\Party\Application\DTO\PartyRoomPastParty;
use App\Party\Application\DTO\PartyRoomView;
use App\Shared\Domain\Model\Uuid;

/** Party rooms, their remembered people and their past parties, read without a lock. */
interface PartyRoomReadPortInterface
{
    /** @return list<PartyRoomView> the rooms the user owns, the oldest first */
    public function roomsOf(Uuid $ownerUserId): array;

    /** @return list<PartyRoomView> every room on the server, the oldest first */
    public function all(): array;

    public function room(Uuid $roomId): ?PartyRoomView;

    /** @return list<PartyRoomMemberView> the people the room remembers, the first remembered first */
    public function remembered(Uuid $roomId): array;

    /**
     * The ended parties of the room whose recap the viewer reads: they took part and were not
     * removed. A room's recaps stay readable while the room exists.
     *
     * @return list<PartyRoomPastParty> the latest end first
     */
    public function pastParties(Uuid $roomId, Uuid $viewer): array;
}

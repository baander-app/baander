<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyRoom;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface PartyRoomRepositoryInterface
{
    public function save(PartyRoom $room): void;

    public function findByUuid(Uuid $uuid): ?PartyRoom;

    public function findByPublicId(PublicId $publicId): ?PartyRoom;

    /** @return list<PartyRoom> the rooms the user owns, the oldest first */
    public function findByOwner(Uuid $ownerUserId): array;

    /**
     * Locks the room's row until the caller's transaction ends and returns the room as it is
     * stored then, or null when it does not exist. Two starts of a party in the room, and a start
     * and the room's deletion, take turns on this lock; a party's turn that writes the room's
     * remembered list does not wait for it. Refused outside a transaction, where the lock would
     * end with the statement.
     */
    public function lock(Uuid $uuid): ?PartyRoom;

    /**
     * Deletes the room, its remembered list and its ended parties with everything that belongs to
     * them. A running party in it stays, without the room. Requires the transaction that holds
     * the room's lock.
     */
    public function delete(PartyRoom $room): void;
}

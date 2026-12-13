<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * The people a party room remembers: everyone who held an invitation to one of its parties, but
 * its owner, until a host's or an administrator's removal from one of its parties, or the owner,
 * takes them off the list.
 */
interface PartyRoomMemberRepositoryInterface
{
    /** Puts the user on the room's list; the room's owner, and a user already on it, change nothing. */
    public function remember(Uuid $roomId, Uuid $userId, DateTimeImmutable $at): void;

    /** @return bool whether the user was on the room's list */
    public function forget(Uuid $roomId, Uuid $userId): bool;

    public function remembers(Uuid $roomId, Uuid $userId): bool;
}

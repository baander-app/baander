<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyItem;
use App\Shared\Domain\Model\Uuid;

interface PartyItemRepositoryInterface
{
    public function save(PartyItem $item): void;

    /** Deletes the item; an item already gone is left as it is. */
    public function remove(PartyItem $item): void;

    /**
     * The session's items in queue order: by position, then by ID.
     *
     * @return list<PartyItem>
     */
    public function findBySession(Uuid $sessionId): array;

    /** Clears the adder of every item the user added; each item keeps the adder's name. */
    public function clearAdder(Uuid $userId): void;
}

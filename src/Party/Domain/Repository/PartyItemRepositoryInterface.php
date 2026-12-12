<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyItem;
use App\Shared\Domain\Model\Uuid;

interface PartyItemRepositoryInterface
{
    public function save(PartyItem $item): void;

    /**
     * The session's items in queue order: by position, then by ID.
     *
     * @return list<PartyItem>
     */
    public function findBySession(Uuid $sessionId): array;
}

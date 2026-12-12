<?php

declare(strict_types=1);

namespace App\Party\Domain\Repository;

use App\Party\Domain\Model\PartyBar;
use App\Shared\Domain\Model\Uuid;

interface PartyBarRepositoryInterface
{
    /** Stores a new bar. A bar never changes, so saving a stored one writes nothing. */
    public function save(PartyBar $bar): void;

    public function findByUserAndSession(Uuid $userId, Uuid $sessionId): ?PartyBar;

    /** Lifts the bar. */
    public function delete(PartyBar $bar): void;
}

<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Model\OutroDecision;
use App\Shared\Domain\Model\Uuid;

interface OutroDecisionStoreInterface
{
    public function find(Uuid $linkId): ?OutroDecision;

    public function save(OutroDecision $decision, Uuid $libraryId, Uuid $seasonId, int $generation): bool;
}

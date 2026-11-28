<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface IntroAnalysisRequestPort
{
    public function requestSeason(Uuid $libraryId, Uuid $seasonId): void;
}

<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Shared\Domain\Model\Uuid;

final readonly class RunIntroAnalysisInlineCommand
{
    public function __construct(public Uuid $libraryId, public Uuid $seasonId)
    {
    }
}

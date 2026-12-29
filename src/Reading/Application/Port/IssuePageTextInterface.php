<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Shared\Domain\Model\Uuid;

interface IssuePageTextInterface
{
    /** Empty for a page without a text layer. */
    public function of(Uuid $copy, int $page): string;
}

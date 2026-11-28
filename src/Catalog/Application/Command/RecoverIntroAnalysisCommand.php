<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

final readonly class RecoverIntroAnalysisCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Resume pending and interrupted TV intro analysis.';
    }
    public static function schedulerParameters(): array
    {
        return [];
    }
}

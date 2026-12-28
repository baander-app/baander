<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/** Starts a round of measurements for the songs that are new or changed. The initial schedule runs it every hour. */
final readonly class MeasureSongSoundsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Measure how new and changed songs sound, for the recommendations of similar songs.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

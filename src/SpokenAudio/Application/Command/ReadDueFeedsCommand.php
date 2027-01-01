<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/** Has the feeds read whose time has come. A migration schedules it every 15 minutes. */
final readonly class ReadDueFeedsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Look for new episodes of the podcasts that Bånder follows, every hour for those that had one lately and more rarely for others.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

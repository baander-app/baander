<?php

declare(strict_types=1);

namespace App\Transcode\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;
use App\Transcode\Application\CommandHandler\SweepTranscodeCacheHandler;

/**
 * Sweeps the transcode cache, as `app:transcode:cache-sweep` does with its default active window.
 *
 * A migration schedules it daily. The budget is whole gigabytes, because the scheduler accepts a JSON
 * integer only for an integer parameter.
 */
final readonly class SweepTranscodeCacheCommand implements SchedulableCommandInterface
{
    public const int DEFAULT_MAX_GB = 50;

    public function __construct(
        public int $ttlHours = SweepTranscodeCacheHandler::DEFAULT_TTL_HOURS,
        public int $maxGb = self::DEFAULT_MAX_GB,
    ) {
    }

    public static function schedulerDescription(): string
    {
        return 'Delete idle transcode cache units by age and size budget and the files of disc menu sessions no worker can run again, fail the disc menu sessions whose worker stopped, and delete the disc menu sessions that ended more than a day ago.';
    }

    public static function schedulerParameters(): array
    {
        return [
            'ttlHours' => [
                'type' => 'int',
                'required' => false,
                'description' => 'Hours since a cache unit\'s newest file before it is deleted.',
                'default' => SweepTranscodeCacheHandler::DEFAULT_TTL_HOURS,
            ],
            'maxGb' => [
                'type' => 'int',
                'required' => false,
                'description' => 'Cache size budget in whole gigabytes; the least recently written units beyond it are evicted.',
                'default' => self::DEFAULT_MAX_GB,
            ],
        ];
    }
}

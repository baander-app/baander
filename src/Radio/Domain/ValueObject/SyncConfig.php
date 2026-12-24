<?php

declare(strict_types=1);

namespace App\Radio\Domain\ValueObject;

use Cron\CronExpression;
use DateTimeImmutable;

final readonly class SyncConfig
{
    /** The schedule of the source that Baander creates by itself. */
    public const string DEFAULT_SCHEDULE = '0 */6 * * *';

    /**
     * @param string $syncUrl URL to the source API
     * @param string|null $schedule Cron expression of the scheduled sync; without one only a request syncs
     * @param array<string, mixed> $config Additional source-specific configuration
     */
    public function __construct(
        public string $syncUrl,
        public ?string $schedule,
        public array $config = [],
    ) {
    }

    /** Whether the schedule has come due since the last sync. */
    public function isDue(?DateTimeImmutable $lastSyncedAt, DateTimeImmutable $now): bool
    {
        if ($this->schedule === null || !CronExpression::isValidExpression($this->schedule)) {
            return false;
        }

        return $lastSyncedAt === null
            || new CronExpression($this->schedule)->getPreviousRunDate($now, allowCurrentDate: true) > $lastSyncedAt;
    }
}

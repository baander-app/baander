<?php

declare(strict_types=1);

namespace App\Radio\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/**
 * Queues the station sync of each subscribed country whose radio source is due by its own cron
 * expression. A migration schedules it every 15 minutes, so that is how exactly a source's
 * schedule is kept.
 */
final readonly class SyncDueRadioCountriesCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Fetch the radio stations of the countries users subscribe to, as often as each radio source\'s sync schedule says.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

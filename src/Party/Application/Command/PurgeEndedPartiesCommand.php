<?php

declare(strict_types=1);

namespace App\Party\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/**
 * Deletes the parties that ended 30 or more days ago, with their queues, participations,
 * invitations, bars, join requests and events; their recaps are no longer readable by then. A
 * party room's parties stay, readable while the room exists.
 *
 * A migration schedules it daily; `app:party:purge` dispatches the same command on demand.
 */
final readonly class PurgeEndedPartiesCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Delete the parties that ended 30 or more days ago, once their recaps are no longer readable.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

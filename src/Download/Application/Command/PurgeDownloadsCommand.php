<?php

declare(strict_types=1);

namespace App\Download\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/**
 * Ends the downloads whose files the server no longer keeps and removes the files nothing needs:
 * it expires fetched downloads past their grace period, releases ready ones no device fetched within
 * the unfetched days, removes the files of ended downloads and estimates and of directories without
 * a download, and queues again the Original checksums nothing works on.
 *
 * A migration schedules it every 15 minutes; `app:download:purge` dispatches the same command on
 * demand.
 */
final readonly class PurgeDownloadsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Remove the files of downloads past their grace period, of ended downloads and of directories without a download, and release files left unfetched.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

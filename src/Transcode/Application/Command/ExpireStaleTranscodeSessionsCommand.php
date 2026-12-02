<?php

declare(strict_types=1);

namespace App\Transcode\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

final readonly class ExpireStaleTranscodeSessionsCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'End transcode sessions whose client has left, so their worker stops.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

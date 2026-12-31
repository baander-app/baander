<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/** Starts a round that recognizes the words of pages without text. The initial schedule runs it every hour. */
final readonly class RecognizePagesCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Recognize the words of magazine pages that are only pictures.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

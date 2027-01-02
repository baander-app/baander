<?php

declare(strict_types=1);

namespace App\Reading\Application\Command;

use App\Scheduler\Domain\Model\SchedulableCommandInterface;

/** Starts a round that recognizes the words of pages without text, and one that finds the languages of titles. The initial schedule runs it every hour. */
final readonly class RecognizePagesCommand implements SchedulableCommandInterface
{
    public static function schedulerDescription(): string
    {
        return 'Recognize the words of magazine pages that are only pictures, and find the languages of titles.';
    }

    public static function schedulerParameters(): array
    {
        return [];
    }
}

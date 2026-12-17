<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Monolog\LogRecord;
use Symfony\Bridge\Monolog\Handler\ConsoleHandler;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * For {@see ConsoleHandler}, whose output formatter reads `<tag>` markup: the line's `<` and `>`
 * are escaped, so the console writes the JSON line {@see EscapingJsonFormatter} built.
 */
final class ConsoleJsonFormatter extends EscapingJsonFormatter
{
    public function format(LogRecord $record): string
    {
        return OutputFormatter::escape(parent::format($record));
    }
}

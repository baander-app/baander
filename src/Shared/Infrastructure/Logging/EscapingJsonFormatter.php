<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

class EscapingJsonFormatter extends JsonFormatter
{
    /** Monolog's encoder escapes C0 controls itself and leaves DEL and C1 raw under `JSON_UNESCAPED_UNICODE`. */
    private const string CONTROL = '/\x7f|\xc2[\x80-\x9f]/';

    public function format(LogRecord $record): string
    {
        return preg_replace_callback(self::CONTROL, self::unicodeEscape(...), parent::format($record))
            ?? throw new \LogicException('The control character pattern failed.');
    }

    /** @param array<array-key, string> $match */
    private static function unicodeEscape(array $match): string
    {
        return sprintf('\\u%04x', mb_ord($match[0], 'UTF-8'));
    }
}

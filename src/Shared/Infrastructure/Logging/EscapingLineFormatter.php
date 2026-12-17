<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Monolog\Formatter\LineFormatter;
use Monolog\LogRecord;

class EscapingLineFormatter extends LineFormatter
{
    /**
     * Matched by bytes, so a message holding invalid UTF-8 is escaped too and keeps its other
     * bytes. A C1 control is `C2 80` to `C2 9F` in UTF-8; `C2` is never a continuation byte.
     */
    private const string CONTROL = '/[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]/';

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

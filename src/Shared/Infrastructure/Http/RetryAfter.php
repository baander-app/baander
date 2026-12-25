<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use DateTimeImmutable;
use DateTimeZone;

/** The wait a server asks for in a `Retry-After` header: whole seconds, or an HTTP date (RFC 9110, 10.2.3). */
final class RetryAfter
{
    /** IMF-fixdate, then the two obsolete forms a recipient still has to accept. */
    private const array DATE_FORMATS = ['!D, d M Y H:i:s \G\M\T', '!l, d-M-y H:i:s \G\M\T', '!D M j H:i:s Y'];

    /**
     * The seconds from now until the time the header names, rounded up; 0 for a date that has
     * passed. Null when the header is missing or names neither. A number too large for an integer
     * is the largest one.
     */
    public static function seconds(?string $header, DateTimeImmutable $now): ?int
    {
        $value = trim($header ?? '');
        if (ctype_digit($value)) {
            return (int) $value;
        }
        foreach (self::DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));
            if ($date !== false) {
                return max(0, (int) ceil((float) $date->format('U.u') - (float) $now->format('U.u')));
            }
        }

        return null;
    }
}

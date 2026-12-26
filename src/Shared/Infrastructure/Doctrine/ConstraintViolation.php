<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Throwable;

/**
 * Tells which constraint a PostgreSQL error names. pdo_pgsql reports it only in the message: its
 * first line names the relation and the constraint, and the DETAIL line after it holds the row's
 * values, which may be a member's input. A server that translates its messages quotes names its own
 * way, so a name is matched as a whole word rather than with its quotes.
 */
final class ConstraintViolation
{
    public static function names(Throwable $error, string ...$constraints): bool
    {
        preg_match_all('/\w+/', explode("\n", $error->getMessage(), 2)[0], $words);

        return array_intersect($constraints, $words[0]) !== [];
    }
}

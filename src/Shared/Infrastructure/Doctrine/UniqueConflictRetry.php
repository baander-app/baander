<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Runs statements that move rows onto a unique key other sessions insert under.
 *
 * Under READ COMMITTED a statement's snapshot misses a row that another session has stored under
 * the key and not committed. A move onto the key then waits for that session and fails once it
 * commits. The statements run in a nested DBAL transaction, a savepoint inside the caller's
 * transaction; rolled back to it, they run again and see the committed row.
 */
final class UniqueConflictRetry
{
    /** Each attempt after the first needs another conflicting row committed while the move waited. */
    private const int ATTEMPTS = 3;

    /** @param \Closure(Connection): void $statements */
    public static function run(Connection $connection, string $constraint, \Closure $statements): void
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                $connection->transactional($statements);

                return;
            } catch (UniqueConstraintViolationException $violation) {
                if ($attempt === self::ATTEMPTS || !ConstraintViolation::names($violation, $constraint)) {
                    throw $violation;
                }
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Connection;
use LogicException;

/**
 * How long PostgreSQL works on a query of the web server before it cancels it.
 *
 * The PostgreSQL I/O of a Swoole worker does not yield, so a query that waits for a lock, or
 * runs away, stops every request and WebSocket of its worker. A connection asks for both limits
 * in its start-up options, and the pooler keeps them per client (`track_extra_parameters`), so
 * workers and console commands, which reach the same server connections, have none.
 *
 * The switch is process-wide because connections are also opened outside the container's
 * middleware (DedicatedConnectionFactory). Only the web server turns it on, in its master, and
 * the workers it forks inherit it.
 */
final class QueryLimits
{
    /**
     * Below the 30 seconds after which the web app and the native clients give a read up, so
     * the server's answer reaches them.
     */
    public const int STATEMENT_MILLISECONDS = 20_000;

    /** Applies to each wait for a lock, not to their sum. */
    public const int LOCK_MILLISECONDS = 5_000;

    private static bool $enabled = false;

    public static function enable(): void
    {
        self::$enabled = true;
    }

    public static function disable(): void
    {
        self::$enabled = false;
    }

    /** libpq's `options` as a DSN parameter, quoted because its value holds spaces; empty without limits. */
    public static function dsnParameter(): string
    {
        return self::$enabled
            ? sprintf(";options='-c statement_timeout=%d -c lock_timeout=%d'", self::STATEMENT_MILLISECONDS, self::LOCK_MILLISECONDS)
            : '';
    }

    /**
     * Gives the statements of the current transaction more time, and leaves a connection without a
     * limit without one. The limit on lock waits stays: a long statement needs time to work, not
     * patience for a lock that holds its whole worker.
     */
    public static function extendStatements(Connection $connection, int $seconds): void
    {
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Outside a transaction the longer limit would end with its own statement.');
        }

        $connection->executeStatement("SELECT set_config('statement_timeout', ?, true) WHERE current_setting('statement_timeout') <> '0'", [$seconds . 's']);
    }
}

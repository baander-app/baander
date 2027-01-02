<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Application\Exception\DatabaseTimeZoneException;
use App\Shared\Infrastructure\Doctrine\Platform\ConnectionRefusal;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Refuses a database whose default time zone is not UTC.
 *
 * Every connection sets its session zone to UTC on connect, so `SHOW TimeZone` answers UTC
 * whatever the server's default is. The default is `reset_val` of `TimeZone` in `pg_settings`:
 * the zone a session starts with, from the server configuration and any database or role
 * setting, before the connection's own `SET TIME ZONE`. Through the pooler that is the server
 * connection's start value; a direct libpq client with `PGTZ` set would report its own zone,
 * and the application sets none.
 */
#[Exclude]
final class DatabaseTimeZoneGuard
{
    /** UTC and its IANA links. PostgreSQL matches zone names regardless of case. */
    private const array UTC_NAMES = ['utc', 'etc/utc', 'uct', 'etc/uct', 'universal', 'etc/universal', 'zulu', 'etc/zulu'];
    private const float RETRY_SECONDS = 0.5;

    /** @throws DatabaseTimeZoneException|Exception */
    public static function assertUtcDefault(Connection $connection): void
    {
        $zone = $connection->fetchOne("SELECT reset_val FROM pg_settings WHERE name = 'TimeZone'");
        if (!is_string($zone) || !in_array(strtolower($zone), self::UTC_NAMES, true)) {
            throw DatabaseTimeZoneException::notUtc(is_string($zone) ? $zone : null);
        }
    }

    /**
     * Checks the database at $databaseUrl on a connection of its own, closed before returning.
     *
     * @throws DatabaseTimeZoneException|Exception
     */
    public static function assertUtcDefaultAt(#[\SensitiveParameter] string $databaseUrl): void
    {
        $connection = DedicatedConnectionFactory::fromUrl($databaseUrl);
        try {
            self::assertUtcDefault($connection);
        } finally {
            $connection->close();
        }
    }

    /**
     * As assertUtcDefaultAt(), for a process that starts while the database is busy or restarts: a
     * database that gives no answer is asked again until the deadline. One that refuses the
     * connection would refuse it again, so that ends the wait at once.
     *
     * @param float $deadline on the host's monotonic clock, in seconds
     * @param Closure(): bool $stopped asked before each repetition
     * @param Closure(?ConnectionRefusal): void $failed called for the first failure and for a refusal; null means no answer yet
     * @return bool false when the caller was stopped first
     * @throws DatabaseTimeZoneException|Exception
     */
    public static function awaitUtcDefaultAt(#[\SensitiveParameter] string $databaseUrl, float $deadline, Closure $stopped, Closure $failed): bool
    {
        for ($attempt = 1; ; ++$attempt) {
            try {
                self::assertUtcDefaultAt($databaseUrl);

                return true;
            } catch (Exception $error) {
                $refusal = ConnectionRefusal::of($error);
                if ($attempt === 1 || $refusal !== null) {
                    $failed($refusal);
                }
                if ($refusal !== null || hrtime(true) / 1e9 + self::RETRY_SECONDS >= $deadline) {
                    throw $error;
                }
            }
            usleep((int) (self::RETRY_SECONDS * 1e6));
            if ($stopped()) {
                return false;
            }
        }
    }
}

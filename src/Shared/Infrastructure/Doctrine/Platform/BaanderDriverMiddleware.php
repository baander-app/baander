<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware as MiddlewareInterface;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\ServerVersionProvider;

/**
 * Driver middleware that wraps the PostgreSQL driver to return
 * BaanderPostgreSQLPlatform instead of the default PostgreSQLPlatform.
 *
 * This ensures all schema operations use our custom platform that
 * supports pgroonga, GIN with operator classes, and WITH options.
 *
 * Every PostgreSQL connection also pins its session time zone to UTC, so the
 * text form of an instant and zone-dependent SQL (`::date`, `date_trunc`) do
 * not depend on the server's or the client's default zone.
 *
 * Every pdo_pgsql connection carries libpq's tcp_user_timeout and TCP keepalive settings.
 * Those of the web server carry its limits on queries as well.
 * DoctrineBundle's connection and DedicatedConnectionFactory's both pass through this middleware.
 */
#[AsMiddleware(priority: 1)]
class BaanderDriverMiddleware implements MiddlewareInterface
{
    /**
     * How long a pdo_pgsql socket may hold sent data the server has not acknowledged,
     * the opening SYN included, before the kernel ends the connection.
     *
     * With the swoole extension loaded, a pdo_pgsql connect does not end at libpq's
     * connect_timeout (PDO::ATTR_TIMEOUT): one to an address that stopped answering, such as a
     * stopped database container's, waits out the kernel's SYN retries, about two minutes, and
     * the PostgreSQL I/O of a Swoole worker does not yield, so the whole worker waits. On an open
     * connection the bound ends one whose server host stopped acknowledging, not a slow query:
     * the host acknowledges the query's bytes before it runs it.
     */
    public const int TCP_USER_TIMEOUT_MILLISECONDS = 10_000;

    /**
     * When and how often an idle pdo_pgsql socket probes its peer. A client that waits for a
     * result has no unacknowledged data, so tcp_user_timeout has nothing to time until a probe
     * goes out; the kernel's default sends the first one after two hours. A host that vanishes
     * while its query runs ends the connection at the second probe, after 15 seconds.
     */
    public const int KEEPALIVE_IDLE_SECONDS = 10;
    public const int KEEPALIVE_INTERVAL_SECONDS = 5;

    public function wrap(Driver $driver): Driver
    {
        return new class($driver) implements Driver {
            public function __construct(
                private readonly Driver $inner,
            ) {
            }

            public function connect(
                #[\SensitiveParameter]
                array $params,
            ): Driver\Connection {
                $connection = $this->inner->connect(self::withConnectionBounds($params));
                if ($this->inner->getDatabasePlatform($connection) instanceof PostgreSQLPlatform) {
                    $connection->exec("SET TIME ZONE 'UTC'");
                }

                return $connection;
            }

            public function getDatabasePlatform(ServerVersionProvider $versionProvider): AbstractPlatform
            {
                $platform = $this->inner->getDatabasePlatform($versionProvider);

                if ($platform instanceof PostgreSQLPlatform && !($platform instanceof BaanderPostgreSQLPlatform)) {
                    return new BaanderPostgreSQLPlatform();
                }

                return $platform;
            }

            public function getExceptionConverter(): Driver\API\ExceptionConverter
            {
                return new BaanderExceptionConverter($this->inner->getExceptionConverter());
            }

            /**
             * DBAL's pdo_pgsql driver writes the DSN from the parameters it knows, `host` first
             * and unescaped, so a libpq parameter it has no key for rides on the host. Without a
             * host, libpq connects to PGHOST or its local socket, and the parameters stay as given.
             *
             * @param array<string, mixed> $params
             * @return array<string, mixed>
             */
            private static function withConnectionBounds(#[\SensitiveParameter] array $params): array
            {
                $host = $params['host'] ?? null;
                if (($params['driver'] ?? null) !== 'pdo_pgsql' || !is_string($host) || $host === '') {
                    return $params;
                }
                $params['host'] = $host
                    . ';tcp_user_timeout=' . BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS
                    . ';keepalives_idle=' . BaanderDriverMiddleware::KEEPALIVE_IDLE_SECONDS
                    . ';keepalives_interval=' . BaanderDriverMiddleware::KEEPALIVE_INTERVAL_SECONDS
                    . QueryLimits::dsnParameter();

                return $params;
            }
        };
    }
}

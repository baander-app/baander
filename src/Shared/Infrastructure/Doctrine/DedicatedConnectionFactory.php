<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\Platform\BaanderConnection;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Pdo\Pgsql;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A DBAL connection of its own, outside DoctrineBundle's connection and its transactions,
 * with the same connection class and driver middleware: the Baander platform and a UTC session time zone.
 *
 * Server-side named statements stay disabled, as on DoctrineBundle's connection: these
 * connections run through a transaction-mode PgBouncer, and libpq 15 frees a named
 * statement with SQL DEALLOCATE, which PgBouncer passes to a server that never saw the
 * name, aborting the transaction.
 */
#[Exclude]
final class DedicatedConnectionFactory
{
    public static function fromUrl(#[\SensitiveParameter] string $databaseUrl): Connection
    {
        return self::fromParams((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($databaseUrl));
    }

    /**
     * @param array<string, mixed> $params DBAL connection parameters, as DsnParser returns them
     */
    public static function fromParams(#[\SensitiveParameter] array $params): Connection
    {
        $configuration = (new Configuration())->setMiddlewares([new BaanderDriverMiddleware()]);
        $params['driverOptions'] = [Pgsql::ATTR_DISABLE_PREPARES => true] + ($params['driverOptions'] ?? []);

        return DriverManager::getConnection(['wrapperClass' => BaanderConnection::class] + $params, $configuration);
    }
}

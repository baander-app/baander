<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Shared\Infrastructure\Doctrine\InitialSchemaGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use Psr\Log\NullLogger;

/**
 * Creates the application schema in an empty fixture namespace using provisioned extensions.
 *
 * @phpstan-type Seed array{query: Query, triggers: bool}
 */
final class FinalSchemaBootstrap
{
    /**
     * @return list<Seed> the statements that left rows, in order, and whether the tables with rows had
     *     triggers by then: a statement that ran before them recorded no change
     */
    public static function bootstrap(Connection $connection): array
    {
        $schema = $connection->fetchOne('SELECT current_schema()');
        if (!is_string($schema) || $schema === '') {
            throw new \LogicException('The fixture connection needs a current schema.');
        }
        InitialSchemaGuard::assertSchemaEmpty($connection, $schema);
        $connection->executeStatement('SET search_path TO ' . $connection->quoteIdentifier($schema) . ', public');
        $files = glob(dirname(__DIR__, 2) . '/migrations/Version*.php');
        if ($files === false || $files === []) {
            throw new \LogicException('No application migrations found.');
        }
        sort($files, SORT_STRING);

        return $connection->transactional(static function (Connection $connection) use ($files): array {
            $seeds = [];
            foreach ($files as $file) {
                require_once $file;
                $class = 'DoctrineMigrations\\' . basename($file, '.php');
                $migration = new $class($connection, new NullLogger());
                $migration->up(new Schema());
                foreach ($migration->getSql() as $query) {
                    $sql = $query->getStatement();
                    if (preg_match('/\ACREATE EXTENSION\b/i', ltrim($sql)) === 1) {
                        continue;
                    }
                    $rows = $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
                    if ($rows > 0) {
                        $seeds[] = ['query' => $query, 'triggers' => self::filledTablesHaveTriggers($connection)];
                    }
                }
            }

            return $seeds;
        });
    }

    private static function filledTablesHaveTriggers(Connection $connection): bool
    {
        return (bool) $connection->fetchOne(<<<'SQL'
            SELECT EXISTS (
                SELECT FROM pg_trigger
                JOIN pg_class ON pg_class.oid = tgrelid
                WHERE relnamespace = CAST(quote_ident(current_schema()) AS regnamespace) AND NOT tgisinternal AND pg_relation_size(tgrelid) > 0
            )
            SQL);
    }
}

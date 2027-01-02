<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Tools\DsnParser;

/**
 * The application's schema for tests that commit, built once for each test process.
 *
 * The first test gets a new schema. A later one gets the same schema with the rows and sequences of
 * a new build, or another new one if the tests before it changed anything else or still hold a lock.
 * The work runs on a connection of its own that ends before the test goes on, so neither the
 * transaction DAMA wraps around a kernel's connection nor a recorded lock order contains it.
 *
 * @phpstan-import-type Seed from FinalSchemaBootstrap
 */
final class FixtureSchema
{
    /** The planner takes a table it has no statistics for as ten pages large, however few it has. */
    private const int PAGES_WITHOUT_INFLUENCE = 10;

    private static ?self $current = null;

    /** @var array<string, int> the process that built each schema that still exists, by the schema's name */
    private static array $built = [];

    /**
     * @param list<Seed> $seeds
     * @param list<string> $seeded the quoted names of the tables that have rows after a build
     */
    private function __construct(
        private readonly string $name,
        private readonly array $seeds,
        private readonly array $seeded,
        private readonly string $digest,
    ) {}

    /**
     * @param string $prefix starts the schema's name; the first test of a process decides it
     * @return string the name of the schema, for the search path of the test's own connections
     */
    public static function take(string $prefix): string
    {
        $connection = self::connect();
        try {
            if (self::$current?->restore($connection) !== true) {
                self::drop($connection);
                self::$current = self::build($connection, $prefix . '_' . bin2hex(random_bytes(8)));
            }

            return self::$current->name;
        } finally {
            $connection->close();
        }
    }

    private static function connect(): Connection
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            throw new \LogicException('A schema for a test needs the disposable PostgreSQL that OUTBOX_TEST_DATABASE_URL names.');
        }

        return DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
    }

    private static function build(Connection $connection, string $name): self
    {
        if (self::$current === null) {
            register_shutdown_function(self::dropAtEnd(...));
        }
        $schema = $connection->quoteIdentifier($name);
        $connection->executeStatement('CREATE SCHEMA ' . $schema);
        self::$built[$name] = getmypid();
        $connection->executeStatement('SET search_path TO ' . $schema . ', public');
        $seeds = FinalSchemaBootstrap::bootstrap($connection);
        // An index that a migration creates on rows leaves their number in the table's statistics. The TRUNCATE of
        // restore() takes it away, and the schema would differ from its own build.
        $connection->executeQuery(
            "SELECT pg_clear_relation_stats(CAST(? AS text), CAST(relname AS text)) FROM pg_class WHERE relnamespace = CAST(? AS regnamespace) AND relkind = 'r' AND reltuples >= 0",
            [$name, $schema],
        )->free();

        return new self($name, $seeds, array_keys(array_filter(self::tables($connection, $name))), self::digest($connection, $name));
    }

    /** Whether the schema is as after its build again. Any doubt, a database error included, is a no. */
    private function restore(Connection $connection): bool
    {
        try {
            return $connection->transactional(function (Connection $connection): bool {
                $connection->executeStatement('SET LOCAL search_path TO ' . $connection->quoteIdentifier($this->name) . ', public');
                $connection->executeStatement("SET LOCAL lock_timeout = '2s'");
                // A session that a test left in a transaction holds one of these locks, also for rows nobody else sees yet.
                $connection->executeStatement('LOCK TABLE ' . implode(', ', array_keys(self::tables($connection, $this->name))) . ' IN ACCESS EXCLUSIVE MODE');
                $tables = self::tables($connection, $this->name);
                if (self::digest($connection, $this->name) !== $this->digest || max($tables) > self::PAGES_WITHOUT_INFLUENCE) {
                    return false;
                }
                self::triggers($connection, false);
                // Rows that come back every time would add pages with DELETE. For the other tables TRUNCATE is
                // slow, because it takes every table that refers to them along.
                $connection->executeStatement('TRUNCATE ' . implode(', ', $this->seeded));
                foreach (array_keys(array_filter($tables)) as $table) {
                    $connection->executeStatement('DELETE FROM ' . $table);
                }
                $connection->executeQuery(
                    "SELECT setval(format('%I.%I', schemaname, sequencename), start_value, false) FROM pg_sequences WHERE schemaname = ?",
                    [$this->name],
                )->free();
                foreach ($this->seeds as ['query' => $query, 'triggers' => $triggers]) {
                    self::triggers($connection, $triggers);
                    $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
                }

                return true;
            });
        } catch (Exception) {
            return false;
        }
    }

    /** Foreign keys are triggers too, so without them rows go in any order and capture nothing. */
    private static function triggers(Connection $connection, bool $fire): void
    {
        $connection->executeStatement('SET LOCAL session_replication_role = ' . ($fire ? 'origin' : 'replica'));
    }

    /** @return array<string, int> each table's pages by its quoted name; deleted rows keep theirs */
    private static function tables(Connection $connection, string $name): array
    {
        return $connection->fetchAllKeyValue(
            <<<'SQL'
                SELECT quote_ident(relname), pg_relation_size(oid) / CAST(current_setting('block_size') AS integer)
                FROM pg_class
                WHERE relnamespace = CAST(? AS regnamespace) AND relkind = 'r'
                ORDER BY relname
                SQL,
            [$connection->quoteIdentifier($name)],
        );
    }

    /**
     * Everything about the schema that a new build decides, apart from rows and sequence values. An
     * object's `xmin` is the transaction that last wrote its catalog row, so it tells a replaced
     * function or a changed column. VACUUM and ANALYZE set the size of a table, which the planner goes by.
     */
    private static function digest(Connection $connection, string $name): string
    {
        return (string) $connection->fetchOne(
            <<<'SQL'
                WITH own AS MATERIALIZED (SELECT * FROM pg_class WHERE relnamespace = CAST(quote_ident(:name) AS regnamespace))
                SELECT md5(string_agg(entry, ',' ORDER BY entry))
                FROM (
                    SELECT concat_ws('.', 'relation', oid, relname, relkind, relpersistence, relrowsecurity, reloptions, relacl) FROM own
                    UNION ALL SELECT concat_ws('.', 'size', oid, relpages, reltuples) FROM own WHERE relkind = 'r'
                    UNION ALL SELECT concat_ws('.', 'column', attrelid, attnum, xmin) FROM pg_attribute WHERE attrelid = ANY (ARRAY(SELECT oid FROM own WHERE relkind = 'r')) AND attnum > 0
                    UNION ALL SELECT concat_ws('.', 'constraint', oid, xmin) FROM pg_constraint WHERE conrelid = ANY (ARRAY(SELECT oid FROM own WHERE relkind = 'r'))
                    UNION ALL SELECT concat_ws('.', 'trigger', oid, xmin) FROM pg_trigger WHERE tgrelid = ANY (ARRAY(SELECT oid FROM own WHERE relkind = 'r'))
                    UNION ALL SELECT concat_ws('.', 'function', oid, xmin) FROM pg_proc WHERE pronamespace = CAST(quote_ident(:name) AS regnamespace)
                    UNION ALL SELECT concat_ws('.', 'type', oid, xmin) FROM pg_type WHERE typnamespace = CAST(quote_ident(:name) AS regnamespace)
                ) AS entries (entry)
                SQL,
            ['name' => $name],
        );
    }

    /** A failure here would turn the exit code of a passing run into an error, over a database that is thrown away. */
    private static function dropAtEnd(): void
    {
        if (!in_array(getmypid(), self::$built, true)) {
            return;
        }
        try {
            self::drop(self::connect());
        } catch (Exception) {
        }
    }

    /** Drops this process's schemas. One that another session still locks stays for the next attempt. */
    private static function drop(Connection $connection): void
    {
        foreach (array_keys(self::$built, getmypid(), true) as $name) {
            try {
                $connection->executeStatement("SET lock_timeout = '2s'");
                $connection->executeStatement('DROP SCHEMA ' . $connection->quoteIdentifier($name) . ' CASCADE');
                unset(self::$built[$name]);
            } catch (Exception) {
            }
        }
        $connection->executeStatement('RESET lock_timeout');
    }
}

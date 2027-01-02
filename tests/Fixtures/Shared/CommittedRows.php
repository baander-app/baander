<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Assert;

/**
 * What a test that commits leaves in the database, which the later tests of its lane share: a relay of the outbox that
 * begins with the events of another test delivers none of its own, and a list has one artist more.
 */
final readonly class CommittedRows
{
    /** Logs and receipts of what the test did. No row that it created leads to them, so the end of the test empties them. */
    private const array LOGS = ['administrator_actions', 'domain_event_outbox', 'query_change_inbox', 'watched_mark_moves'];

    /** What no library owns, so that the deletion of a library leaves it. The end of the test deletes what is new. */
    private const array OF_NO_LIBRARY = ['artists', 'people'];

    /** What the server makes for itself when it first needs it. The end of the test deletes what was not there. */
    private const array MADE_ON_FIRST_USE = ['push_server_keys'];

    /** The client of the web app, which a first test creates for all, and the last revision of each audience. */
    private const array SHARED = ['doctrine_migration_versions', 'oauth_clients', 'query_scope_revision'];

    /**
     * @param array<string, int>          $before
     * @param array<string, list<string>> $kept   the IDs that were in the tables of OF_NO_LIBRARY
     */
    private function __construct(private Connection $connection, private array $before, private array $kept) {}

    /** @param Connection $connection in no transaction, and open until the end of the test */
    public static function watch(Connection $connection): self
    {
        $kept = [];
        foreach (self::OF_NO_LIBRARY as $table) {
            $kept[$table] = array_map(strval(...), $connection->fetchFirstColumn("SELECT id FROM {$table}"));
        }

        return new self($connection, self::count($connection), $kept);
    }

    /** To call once the test has deleted what it created. */
    public function end(): void
    {
        foreach (self::LOGS as $log) {
            $this->connection->executeStatement("DELETE FROM {$log}");
        }
        foreach ($this->kept as $table => $ids) {
            $this->connection->executeStatement("DELETE FROM {$table} WHERE id <> ALL (CAST(? AS uuid[]))", ['{' . implode(',', $ids) . '}']);
        }
        foreach (self::MADE_ON_FIRST_USE as $table) {
            if ($this->before[$table] === 0) {
                $this->connection->executeStatement("DELETE FROM {$table}");
            }
        }
        $now = self::count($this->connection);

        Assert::assertSame([], array_diff_assoc($now, $this->before), 'The test leaves rows for the tests after it.');
    }

    /** @return array<string, int> the rows of each table, without the logs and what the tests share */
    private static function count(Connection $connection): array
    {
        $tables = $connection->fetchFirstColumn(
            "SELECT relname FROM pg_class WHERE relnamespace = CAST('public' AS regnamespace) AND relkind = 'r' AND relname <> ALL (CAST(? AS text[]))",
            ['{' . implode(',', [...self::LOGS, ...self::SHARED]) . '}'],
        );
        $counts = implode(' UNION ALL ', array_map(static fn (string $table): string => "SELECT '{$table}', count(*) FROM {$table}", $tables));

        return array_map(intval(...), $connection->fetchAllKeyValue($counts));
    }
}

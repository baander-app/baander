<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveUpdates;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20270102070000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** An installation is updated while changes wait in its inbox, each as often as a statement recorded it. */
final class InboxScopeMigrationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
    }

    public function testWaitingChangesKeepTheOldestRowOfEachScope(): void
    {
        $this->migrate('down');
        $this->connection->executeStatement('DELETE FROM query_change_inbox');
        $recorded = [['catalog', 'library', 'a'], ['activity', 'user', 'a'], ['catalog', 'library', 'a'], ['catalog', 'library', 'b'], ['activity', 'user', 'a'], ['catalog', 'user', 'a']];
        foreach ($recorded as $scope) {
            $this->connection->executeStatement('INSERT INTO query_change_inbox (family, scope_kind, scope_id) VALUES (?, ?, ?)', $scope);
        }
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM query_change_inbox ORDER BY id');

        $this->migrate('up');

        self::assertSame(
            [[$ids[0], ...$recorded[0]], [$ids[1], ...$recorded[1]], [$ids[3], ...$recorded[3]], [$ids[5], ...$recorded[5]]],
            $this->connection->fetchAllNumeric('SELECT id, family, scope_kind, scope_id FROM query_change_inbox ORDER BY id'),
        );
    }

    public function testTheSchemaIsTheSameAfterTheMigrationIsTakenBackAndRunAgain(): void
    {
        $schema = fn (): array => $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT pg_get_functiondef(oid) FROM pg_proc WHERE pronamespace = CAST('public' AS regnamespace) AND proname ~ '^(query_live|catalog_dirty)'
            UNION ALL SELECT pg_get_triggerdef(oid) FROM pg_trigger WHERE NOT tgisinternal
            UNION ALL SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'query_change_inbox'
            ORDER BY 1
            SQL);
        $migrated = $schema();

        $this->migrate('down');
        self::assertNotSame($migrated, $schema());
        $this->migrate('up');

        self::assertSame($migrated, $schema());
    }

    /** @param 'up'|'down' $direction */
    private function migrate(string $direction): void
    {
        require_once dirname(__DIR__, 3) . '/migrations/Version20270102070000.php';
        $migration = new Version20270102070000($this->connection, new NullLogger());
        $migration->{$direction}(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}

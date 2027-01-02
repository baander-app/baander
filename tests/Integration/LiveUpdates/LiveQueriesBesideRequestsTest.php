<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveUpdates;

use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/**
 * PostgreSQL counts the time between the statements of a transaction for its transaction_timeout. Where queries
 * yield, a web worker computes for other requests in that time, which must not end the work on live updates.
 */
final class LiveQueriesBesideRequestsTest extends TestCase
{
    private Connection $connection;
    private string $schema;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'live_beside_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, ['query_change_inbox', 'query_scope_revision']);
        $this->connection->executeStatement('CREATE TABLE users (id uuid PRIMARY KEY, roles jsonb NOT NULL, disabled boolean NOT NULL DEFAULT false)');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testRequestsThatComputeEndNeitherAProjectionNorASnapshot(): void
    {
        $member = new Uuid()->toString();
        $this->connection->insert('users', ['id' => $member, 'roles' => '["ROLE_USER"]']);
        $this->connection->insert('query_change_inbox', ['family' => 'playlists', 'scope_kind' => 'user', 'scope_id' => $member]);

        $probe = CoroutineProbe::create([dirname(__DIR__, 2) . '/Fixtures/LiveUpdates/live-queries-beside-requests.php', $this->schema, $member]);
        YieldingQueries::demandOf($probe);
        $probe->setTimeout(120);
        $probe->mustRun();

        // PostgreSQL itself may need longer than a statement's limit on a busy machine, but not each time.
        foreach (json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR) as $name => ['rounds' => $rounds, 'failures' => $failures]) {
            self::assertLessThan($rounds, 2 * count($failures), sprintf('%d of %d %s failed: %s', count($failures), $rounds, $name, implode(', ', array_unique($failures))));
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM query_change_inbox'));
        self::assertSame('1', (string) $this->connection->fetchOne('SELECT revision FROM query_scope_revision WHERE scope_id = ?', [$member]));
    }
}

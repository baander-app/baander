<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\Port\ServerControlPortInterface;
use App\Shared\Application\Port\ServerControlResult;
use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Infrastructure\Swoole\ServerDiagnostics;
use App\Tests\Functional\TestCase;
use Doctrine\DBAL\Connection;

final class DatabaseDiagnosticsTest extends TestCase
{
    public function testStatsGiveTheCountersOfTheConnectedDatabase(): void
    {
        $connection = $this->entityManager->getConnection();
        $before = $this->transactions($connection);

        $database = $this->read($connection);

        self::assertSame(['connected', 'deadlocks', 'transactions', 'stats_reset'], array_keys($database));
        self::assertTrue($database['connected']);
        self::assertIsInt($database['deadlocks']);
        self::assertGreaterThan(0, $before);
        self::assertGreaterThanOrEqual($before, $database['transactions']);
        self::assertLessThanOrEqual($this->transactions($connection), $database['transactions']);
    }

    public function testADatabaseThatRefusesTheConnectionGivesTheSectionWithItsError(): void
    {
        $database = $this->read(DedicatedConnectionFactory::fromUrl('postgresql://baander:baander@127.0.0.1:1/baander?serverVersion=18'));

        self::assertSame(['connected', 'error'], array_keys($database));
        self::assertFalse($database['connected']);
        self::assertStringContainsString('127.0.0.1', $database['error']);
    }

    public function testASlowReadEndsAfterASecondAndLeavesTheConnectionUsable(): void
    {
        $connection = $this->entityManager->getConnection();
        // The temporary schema is searched before pg_catalog.
        $connection->executeStatement(<<<'SQL'
            CREATE TEMPORARY VIEW pg_stat_database AS
            SELECT current_database() AS datname, 0 AS deadlocks, 0 AS xact_commit, 0 AS xact_rollback, now() AS stats_reset
            FROM pg_sleep(10)
            SQL);
        $start = microtime(true);

        $database = $this->read($connection);

        self::assertLessThan(5.0, microtime(true) - $start);
        self::assertFalse($database['connected']);
        self::assertStringContainsString('statement timeout', $database['error']);
        self::assertSame(1, $connection->fetchOne('SELECT 1'));
    }

    /** @return array<string, mixed> */
    private function read(Connection $connection): array
    {
        $port = $this->createStub(ServerControlPortInterface::class);
        $port->method('execute')->willReturn(new ServerControlResult([]));
        $redis = static::getContainer()->get(RedisClientFactory::class);
        self::assertInstanceOf(RedisClientFactory::class, $redis);

        return new ServerDiagnostics($port, $redis, $connection)->stats()['database'];
    }

    private function transactions(Connection $connection): int
    {
        return (int) $connection->fetchOne('SELECT xact_commit + xact_rollback FROM pg_stat_database WHERE datname = current_database()');
    }
}

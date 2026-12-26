<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\Doctrine\Platform\LockWaitExceeded;
use App\Shared\Infrastructure\Doctrine\Platform\QueryLimits;
use App\Shared\Infrastructure\Doctrine\Platform\QueryTimeExceeded;
use App\Shared\Infrastructure\Swoole\WebQueryLimits;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The limits as PostgreSQL applies them to a direct connection. That the pooler keeps them per
 * client is the pooler drill's to show.
 */
final class QueryLimitsTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        QueryLimits::disable();
        static::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testOnlyConnectionsOpenedAfterTheWebServerBootedCarryTheLimits(): void
    {
        $before = $this->connect();
        self::assertSame(['0', '0'], self::limits($before));

        (new WebQueryLimits())->boot();

        self::assertSame(['20s', '5s'], self::limits($this->connect()));
        self::assertSame(['20s', '5s'], self::limits(DriverManager::getConnection($this->params(), $this->applicationConnection()->getConfiguration())));
        self::assertSame(['0', '0'], self::limits($before));
    }

    public function testATransactionsOwnLimitReplacesTheGeneralOneUntilItEnds(): void
    {
        QueryLimits::enable();
        $connection = $this->connect();

        $connection->transactional(static function (Connection $connection): void {
            QueryLimits::extendStatements($connection, 120);
            self::assertSame(['2min', '5s'], self::limits($connection));
            $connection->executeStatement("SET LOCAL lock_timeout = '3s'");
            self::assertSame(['2min', '3s'], self::limits($connection));
        });

        self::assertSame(['20s', '5s'], self::limits($connection));
    }

    /** A console command that shares the code with a web request keeps running without a limit. */
    public function testAConnectionWithoutLimitsGetsNone(): void
    {
        $connection = $this->connect();

        $connection->transactional(static function (Connection $connection): void {
            QueryLimits::extendStatements($connection, 120);
            self::assertSame(['0', '0'], self::limits($connection));
        });
    }

    public function testExtendingOutsideATransactionIsRefused(): void
    {
        $this->expectException(LogicException::class);

        QueryLimits::extendStatements($this->connect(), 120);
    }

    public function testEachLimitIsReportedAsItsOwnFault(): void
    {
        $holder = $this->connect();
        $holder->beginTransaction();
        $holder->executeQuery('SELECT pg_advisory_xact_lock(20261226)')->free();
        $connection = $this->connect();

        foreach ([
            LockWaitExceeded::class => ["SET LOCAL lock_timeout = '100ms'", 'SELECT pg_advisory_xact_lock(20261226)'],
            QueryTimeExceeded::class => ["SET LOCAL statement_timeout = '100ms'", 'SELECT pg_sleep(5)'],
        ] as $fault => [$limit, $query]) {
            $connection->beginTransaction();
            $connection->executeStatement($limit);
            try {
                $connection->executeQuery($query);
                self::fail('The limit ended nothing.');
            } catch (LockWaitExceeded | QueryTimeExceeded $caught) {
                self::assertInstanceOf($fault, $caught);
            }
            $connection->rollBack();
        }
        $holder->rollBack();
    }

    private function connect(): Connection
    {
        return DedicatedConnectionFactory::fromParams($this->params());
    }

    /** @return array<string, mixed> Without DAMA's key the static driver opens a connection instead of returning the test's own. */
    private function params(): array
    {
        $params = $this->applicationConnection()->getParams();
        unset($params['dama.connection_key']);

        return $params;
    }

    private function applicationConnection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    /** @return array{string, string} statement_timeout and lock_timeout as the session has them */
    private static function limits(Connection $connection): array
    {
        return [(string) $connection->fetchOne('SHOW statement_timeout'), (string) $connection->fetchOne('SHOW lock_timeout')];
    }
}

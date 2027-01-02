<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Infrastructure\Doctrine\Platform\ConnectionInUse;
use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;

/** Two coroutines that share a connection are a mistake in the code. It must not cut a transaction in two. */
final class SharedConnectionTest extends TestCase
{
    public function testAQueryOfAnotherCoroutineLeavesTheTransactionWhole(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $table = 'shared_connection_' . bin2hex(random_bytes(8));
        $connection->executeStatement('CREATE TABLE ' . $table . ' (number int NOT NULL)');
        try {
            $probe = CoroutineProbe::create([dirname(__DIR__) . '/Fixtures/Swoole/shared-connection.php', $table]);
            YieldingQueries::demandOf($probe);
            $probe->setTimeout(60);
            $probe->mustRun();

            self::assertSame(['writer' => null, 'intruder' => ConnectionInUse::class], json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR));
            self::assertSame([1, 2], $connection->fetchFirstColumn('SELECT number FROM ' . $table . ' ORDER BY number'));
        } finally {
            $connection->executeStatement('DROP TABLE ' . $table);
            $connection->close();
        }
    }
}

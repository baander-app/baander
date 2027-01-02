<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Fixtures\Swoole\CoroutineProbe;
use App\Tests\Fixtures\Swoole\YieldingQueries;
use Doctrine\DBAL\Exception\ConnectionLost;
use PHPUnit\Framework\TestCase;

/** libpq still expects the result of a query whose coroutine was cancelled, so its connection cannot serve another. */
final class CancelledQueryTest extends TestCase
{
    public function testTheNextQueryGetsANewConnection(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $probe = CoroutineProbe::create([dirname(__DIR__) . '/Fixtures/Swoole/cancelled-query.php']);
        YieldingQueries::demandOf($probe);
        $probe->setTimeout(60);
        $probe->mustRun();

        self::assertSame(['failure' => ConnectionLost::class, 'next' => 1], json_decode($probe->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}

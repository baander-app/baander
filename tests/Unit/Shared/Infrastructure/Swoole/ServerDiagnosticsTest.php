<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole;

use App\Shared\Application\Port\ServerControlPortInterface;
use App\Shared\Application\Port\ServerControlResult;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Shared\Infrastructure\Swoole\ServerDiagnostics;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Redis;

final class ServerDiagnosticsTest extends TestCase
{
    public function testStatsReadTheRedisFiguresFromTheClientsAndMemorySections(): void
    {
        $redis = new RecordingRedis();

        $stats = $this->diagnostics($redis)->stats();

        self::assertSame([['clients', 'memory']], $redis->infoSections);
        self::assertSame([
            'connected' => true,
            'ping' => true,
            'db_size' => 42,
            'connected_clients' => 7,
            'used_memory' => 2.0,
            'maxmemory' => 0.0,
        ], $stats['redis']);
    }

    public function testStatsHoldTheWorkerRowsTheRedisAndTheDatabaseFiguresOnly(): void
    {
        $stats = $this->diagnostics(new RecordingRedis())->stats();

        self::assertSame(['workers', 'missing_workers', 'worker_errors', 'redis', 'database'], array_keys($stats));
    }

    public function testADatabaseThatDoesNotAnswerLeavesTheOtherSections(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')->willThrowException(new \RuntimeException('No answer for 01900000-0000-7000-8000-000000000001'));

        $stats = $this->diagnostics(new RecordingRedis(), $connection)->stats();

        self::assertSame(['connected' => false, 'error' => 'No answer for [internal ID]'], $stats['database']);
        self::assertTrue($stats['redis']['connected']);
        self::assertSame([0], array_column($stats['workers'], 'worker_id'));
    }

    public function testStatsReadTheDatabaseOnceForAllWorkers(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('transactional')->willReturn(['connected' => true]);
        $port = $this->createStub(ServerControlPortInterface::class);
        $port->method('execute')->willReturn(new ServerControlResult([0 => [], 1 => [], 2 => []]));

        $stats = new ServerDiagnostics($port, $this->redis(new RecordingRedis()), $connection)->stats();

        self::assertCount(3, $stats['workers']);
        self::assertSame(['connected' => true], $stats['database']);
    }

    public function testWorkerErrorsAndTraceAttributesDoNotExposeInternalIds(): void
    {
        $id = '01900000-0000-7000-8000-000000000001';
        $port = $this->createStub(ServerControlPortInterface::class);
        $port->method('execute')->willReturnOnConsecutiveCalls(
            new ServerControlResult(results: [], errors: [1 => 'Failed for ' . $id]),
            new ServerControlResult([0 => [['attributes' => ['entity' => $id], 'status_message' => 'Failed ' . $id]]]),
        );
        $diagnostics = new ServerDiagnostics($port, $this->redis(new RecordingRedis()), $this->createStub(Connection::class));

        self::assertSame([['worker_id' => 1, 'error' => 'Failed for [internal ID]']], $diagnostics->stats()['worker_errors']);
        self::assertSame('[internal ID]', $diagnostics->spans(10)[0]['attributes']['entity']);
    }

    private function diagnostics(Redis $redis, ?Connection $connection = null): ServerDiagnostics
    {
        $port = $this->createStub(ServerControlPortInterface::class);
        $port->method('execute')->willReturn(new ServerControlResult([0 => []]));

        return new ServerDiagnostics($port, $this->redis($redis), $connection ?? $this->createStub(Connection::class));
    }

    private function redis(Redis $redis): RedisClientFactory
    {
        return new RedisClientFactory('redis://127.0.0.1:6379', connectionFactory: static fn (): Redis => $redis);
    }
}

/** Records the INFO sections it is asked for and answers fixed figures. */
final class RecordingRedis extends Redis
{
    /** @var list<list<string>> */
    public array $infoSections = [];

    /** @return array<string, string> */
    public function info(string ...$sections): array
    {
        $this->infoSections[] = $sections;

        return ['connected_clients' => '7', 'used_memory' => '2097152', 'maxmemory' => '0'];
    }

    public function ping(?string $message = null): string
    {
        return 'PONG';
    }

    public function dbSize(): int
    {
        return 42;
    }
}

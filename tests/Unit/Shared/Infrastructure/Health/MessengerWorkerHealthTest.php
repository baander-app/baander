<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Health;

use App\Shared\Infrastructure\Health\HealthStatus;
use App\Shared\Infrastructure\Health\HealthAlertTable;
use App\Shared\Infrastructure\Health\MessengerWorkerHealth;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Fixtures\Redis\ArrayRedis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Redis;
use Symfony\Component\Clock\MockClock;

final class MessengerWorkerHealthTest extends TestCase
{
    private ArrayRedis $redis;
    private MockClock $clock;
    private MessengerWorkerHealth $health;

    protected function setUp(): void
    {
        $this->redis = new ArrayRedis();
        $this->clock = new MockClock('2026-10-02T10:00:00Z');
        $this->health = $this->health();
    }

    #[DataProvider('heartbeatAges')]
    public function testHeartbeatAgeIsJudgedByPhase(string $phase, int $ageSeconds, HealthStatus $expected): void
    {
        $this->health->record('consumer-0', 'boot-1', $phase);
        $this->clock->sleep($ageSeconds);

        $result = $this->health->check();

        self::assertSame($expected, $result->status);
        self::assertSame('messenger', $result->component);
        self::assertSame($phase, $result->details['phase']);
        self::assertSame($ageSeconds, $result->details['heartbeatAgeSeconds']);
    }

    /** @return iterable<string, array{string, int, HealthStatus}> */
    public static function heartbeatAges(): iterable
    {
        yield 'idle 10 seconds ago' => ['idle', 10, HealthStatus::Healthy];
        yield 'idle 60 seconds ago' => ['idle', 60, HealthStatus::Unhealthy];
        yield 'busy 60 seconds ago' => ['busy', 60, HealthStatus::Healthy];
        yield 'busy 120 seconds ago' => ['busy', 120, HealthStatus::Unhealthy];
        yield 'starting 10 seconds ago' => ['starting', 10, HealthStatus::Healthy];
        // A consumer that recycles at its memory limit writes 'stopped' before its replacement starts.
        yield 'stopped at once' => ['stopped', 0, HealthStatus::NotAvailable];
        yield 'stopped 45 seconds ago' => ['stopped', 45, HealthStatus::NotAvailable];
        yield 'stopped 46 seconds ago' => ['stopped', 46, HealthStatus::Unhealthy];
    }

    public function testEachConsumerReportsItsPhaseTimeAndLastDelivery(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'busy', 12.5, 1_759_399_190);
        $this->clock->sleep(5);
        $this->health->record('scheduled-consumer', 'boot-1', 'idle', 0.25, 1_759_399_100);

        self::assertSame(HealthStatus::Healthy, $this->health->check()->status);
        self::assertSame([
            'consumer' => 'consumer-0', 'phase' => 'busy', 'heartbeatAgeSeconds' => 5,
            'lastDeliveryQueueAgeSeconds' => 12.5, 'lastDeliveryAt' => 1_759_399_190,
            'consumers' => [
                'consumer-0' => ['status' => 'healthy', 'phase' => 'busy', 'heartbeatAgeSeconds' => 5,
                    'lastDeliveryQueueAgeSeconds' => 12.5, 'lastDeliveryAt' => 1_759_399_190],
                'scheduled-consumer' => ['status' => 'healthy', 'phase' => 'idle', 'heartbeatAgeSeconds' => 0,
                    'lastDeliveryQueueAgeSeconds' => 0.25, 'lastDeliveryAt' => 1_759_399_100],
            ],
        ], $this->health->check()->details);
    }

    public function testOneSilentConsumerReadsUnhealthyWhileTheOthersReport(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'idle', 3.0, 1_759_399_190);
        $this->health->record('scheduled-consumer', 'boot-1', 'idle', 1.0, 1_759_399_100);
        $this->clock->sleep(60);
        $this->health->record('consumer-0', 'boot-1', 'busy', 4.0, 1_759_399_250);

        $result = $this->health->check();

        self::assertSame(HealthStatus::Unhealthy, $result->status);
        self::assertSame('scheduled-consumer has not reported for 60 seconds', $result->details['reason']);
        self::assertSame('scheduled-consumer', $result->details['consumer']);
        self::assertSame(1_759_399_250, $result->details['lastDeliveryAt'], 'The last message any consumer took.');
        self::assertSame(['consumer-0' => 'healthy', 'scheduled-consumer' => 'unhealthy'], array_map(static fn (array $consumer): string => $consumer['status'], $result->details['consumers']));

        $this->health->record('scheduled-consumer', 'boot-1', 'starting');
        self::assertSame(HealthStatus::Healthy, $this->health->check()->status, 'Its replacement reports in the same slot.');
    }

    public function testARecyclingConsumerNeitherAlertsNorEndsAnAlert(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'idle');
        $this->health->record('consumer-1', 'boot-1', 'stopped');
        self::assertSame(HealthStatus::NotAvailable, $this->health->check()->status);

        $this->clock->sleep(46);
        $this->health->record('consumer-0', 'boot-1', 'idle');
        self::assertSame(HealthStatus::Unhealthy, $this->health->check()->status, 'No replacement came.');
    }

    public function testOnlyTheBootThatReportedLastIsJudged(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'stopped');
        $this->health->record('consumer-1', 'boot-1', 'stopped');
        $this->clock->sleep(60);
        $this->health->record('consumer-0', 'boot-2', 'starting');

        $result = $this->health->check();

        self::assertSame(HealthStatus::Healthy, $result->status, 'The next boot runs one consumer fewer.');
        self::assertSame(['consumer-0'], array_keys($result->details['consumers']));
        $this->clock->sleep(60);
        self::assertSame(HealthStatus::Unhealthy, $this->health->check()->status);
    }

    public function testAConsumerStartedByHandLeavesNoOutageBehind(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'idle');
        $this->health->record(MessengerWorkerHealth::STANDALONE, '', 'stopped');
        $this->clock->sleep(60);
        $this->health->record('consumer-0', 'boot-1', 'idle');

        self::assertSame(HealthStatus::Healthy, $this->health->check()->status);
    }

    public function testAHeartbeatFromTheFutureReadsHealthy(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'idle');
        $this->clock->modify('-120 seconds');

        self::assertSame(HealthStatus::Healthy, $this->health->check()->status);
    }

    public function testAWorkerThatNeverReportedIsNotAvailable(): void
    {
        self::assertSame(HealthStatus::NotAvailable, $this->health->check()->status);
        self::assertSame(HealthStatus::NotAvailable, $this->health->check()->status, 'Checking alone does not count as a sighting.');
    }

    public function testAHeartbeatSeenBeforeAndNowMissingReadsUnhealthy(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'idle');
        self::assertSame(HealthStatus::Healthy, $this->health->check()->status);

        $this->redis->hashes = [];

        self::assertSame(HealthStatus::Unhealthy, $this->health->check()->status);
        self::assertSame(HealthStatus::NotAvailable, $this->health()->check()->status, 'A process that never saw the key reads it as never reported.');
    }

    public function testUnreachableRedisIsNotAvailable(): void
    {
        $this->health->record('consumer-0', 'boot-1', 'idle');
        self::assertSame(HealthStatus::Healthy, $this->health->check()->status);

        $this->redis->unreachable = true;

        self::assertSame(HealthStatus::NotAvailable, $this->health->check()->status);
    }

    public function testACorruptHeartbeatReadsUnhealthy(): void
    {
        $this->redis->hashes = [MessengerWorkerHealth::KEY => ['consumer-0' => '{broken']];

        self::assertSame(HealthStatus::Unhealthy, $this->health->check()->status);
    }

    public function testRecordThrowsWhenRedisIsUnreachable(): void
    {
        $this->redis->unreachable = true;

        $this->expectException(\RedisException::class);
        $this->health->record('consumer-0', 'boot-1', 'idle');
    }

    private function health(): MessengerWorkerHealth
    {
        $redis = $this->redis;

        return new MessengerWorkerHealth(
            new RedisClientFactory('redis://127.0.0.1:6379', connectionFactory: static fn (): Redis => $redis),
            $this->clock,
            new HealthAlertTable(),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Infrastructure\Redis;

use App\Catalog\Application\Port\QueuedArtistSyncsInterface;
use App\Catalog\Infrastructure\Redis\RedisQueuedArtistSyncs;
use App\Shared\Application\Port\QueuedJobWorkInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;
use App\Tests\Fixtures\Catalog\QueuedArtistSyncsContract;
use PHPUnit\Framework\TestCase;

/**
 * @group integration
 * @group redis
 */
final class RedisQueuedArtistSyncsTest extends TestCase
{
    use QueuedArtistSyncsContract;

    private const string PREFIX = 'catalog:artist_sync:test';

    private RedisClientFactory $redis;
    private RedisQueuedArtistSyncs $syncs;

    protected function setUp(): void
    {
        $this->redis = new RedisClientFactory($_ENV['REDIS_URL'] ?? 'redis://redis:6379');
        $this->syncs = new RedisQueuedArtistSyncs($this->redis, self::PREFIX);
    }

    protected function tearDown(): void
    {
        $this->redis->borrow(static function (\Redis $redis): void {
            $keys = [];
            $cursor = null;
            // SCAN, not KEYS: KEYS is outside the application user's ACL.
            while (($batch = $redis->scan($cursor, self::PREFIX . ':*', 1000)) !== false) {
                $keys = [...$keys, ...$batch];
            }
            if ($keys !== []) {
                $redis->del($keys);
            }
        });
        $this->redis->dispose();
    }

    public function testTheEntriesExpireOnTheirOwn(): void
    {
        [$artistId, $answered, $runId] = [Uuid::v7(), Uuid::v7(), Uuid::v7()];

        $this->reserve($artistId, $runId);
        self::assertEqualsWithDelta(self::GRACE_SECONDS, $this->ttl('queued:' . $artistId->toString()), 1);
        $this->reserveAgain($artistId, $runId);
        self::assertEqualsWithDelta(300 + self::GRACE_SECONDS, $this->ttl('queued:' . $artistId->toString()), 1);

        $this->syncs->markAnswered($answered, self::MBID, 30 * 86_400);
        self::assertEqualsWithDelta(30 * 86_400, $this->ttl('profile-answered:' . $answered->toString() . ':' . self::MBID), 1);

        $this->syncs->recordJobRun('sync-job', $runId, 90);
        $this->syncs->cancelQueuedWork('sync-job');
        self::assertEqualsWithDelta(90, $this->ttl('cancelled_run:' . $runId->toString()), 1);
    }

    public function testAnEarlierDetailsOnlyAnswerDoesNotSuppressPersonReconciliation(): void
    {
        $artistId = Uuid::v7();
        $this->redis->borrow(static function (\Redis $redis) use ($artistId): void {
            $redis->setex(self::PREFIX . ':answered:' . $artistId . ':' . self::MBID, 3600, '1');
        });

        self::assertFalse($this->syncs->isAnswered($artistId, self::MBID));
        self::assertNotNull($this->reserve($artistId));
    }

    private function syncs(): QueuedArtistSyncsInterface&QueuedJobWorkInterface
    {
        return $this->syncs;
    }

    private function ttl(string $key): int
    {
        $name = self::PREFIX . ':' . $key;

        return $this->redis->borrow(static fn (\Redis $redis): int => (int) $redis->ttl($name));
    }
}

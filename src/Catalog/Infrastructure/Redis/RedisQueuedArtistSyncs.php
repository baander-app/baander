<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Redis;

use App\Catalog\Application\Port\QueuedArtistSyncsInterface;
use App\Shared\Application\Port\QueuedJobWorkInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Redis\RedisClientFactory;

/**
 * Keeps the queued marks, the answer marks, the cancelled runs, the runs of finished jobs and the
 * shared due time as Redis keys that expire on their own. Redis errors propagate: a producer that
 * cannot mark an artist queues nothing, and a sync that cannot read its run's state is retried.
 *
 * The shared due time is one key holding the latest due time reserved, in milliseconds on the
 * Redis clock. A reservation reads and moves it in one script together with the artist's mark, so
 * two producers never reserve the same step and never queue the same artist twice. It expires one
 * step after that due time, so a queue with nothing pending starts again at once. Syncs that pause
 * for longer than the queue is keep a second such key, which spaces them from one another.
 *
 * An artist's mark holds the run that queued it, and is empty for a match or an import.
 *
 * It is also the job monitor's way to cancel the syncs of a finished admin sync: the job has
 * queued work while its run is recorded, and cancelling it records the run cancelled for as long
 * as the record would have lasted.
 */
final readonly class RedisQueuedArtistSyncs implements QueuedArtistSyncsInterface, QueuedJobWorkInterface
{
    /**
     * KEYS: the shared due time, the artist's mark, the answer mark and the paused syncs' due time.
     * ARGV: the spacing and the pause in milliseconds, the mark's grace in seconds, whether an
     * existing mark or an answer mark refuses the reservation, the run, and the prefix of the
     * cancelled runs' keys.
     */
    private const string RESERVE = <<<'LUA'
        if ARGV[4] == '1' then
            local run = redis.call('GET', KEYS[2])
            if redis.call('EXISTS', KEYS[3]) == 1 or (run and (run == '' or redis.call('EXISTS', ARGV[6] .. run) == 0)) then
                return -1
            end
        end
        local clock = redis.call('TIME')
        local now = tonumber(clock[1]) * 1000 + math.floor(tonumber(clock[2]) / 1000)
        local spacing, pause = tonumber(ARGV[1]), tonumber(ARGV[2])
        local pace, latest = KEYS[1], tonumber(redis.call('GET', KEYS[1])) or 0
        if pause > 0 and now + pause > latest + spacing then
            pace, latest = KEYS[4], tonumber(redis.call('GET', KEYS[4])) or 0
        end
        local due = math.max(now + pause, latest + spacing)
        redis.call('SET', pace, string.format('%.0f', due), 'PX', string.format('%.0f', math.max(1, due - now + spacing)))
        redis.call('SET', KEYS[2], ARGV[5], 'PX', string.format('%.0f', due - now + tonumber(ARGV[3]) * 1000))
        return due - now
        LUA;

    /** KEYS: the artist's mark. ARGV: the run whose mark it has to be. */
    private const string CLEAR = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then
            return redis.call('DEL', KEYS[1])
        end
        return 0
        LUA;

    public function __construct(
        private RedisClientFactory $redis,
        private string $keyPrefix = 'catalog:artist_sync',
    ) {
    }

    public function reserve(Uuid $artistId, string $musicbrainzId, ?Uuid $runId, int $spacingMs, int $graceSeconds): ?int
    {
        $delay = $this->run($artistId, $runId, $this->answerKey($artistId, $musicbrainzId), $spacingMs, 0, $graceSeconds, refusable: true);

        return $delay < 0 ? null : $delay;
    }

    public function reserveAgain(Uuid $artistId, ?Uuid $runId, int $pauseMs, int $spacingMs, int $graceSeconds): int
    {
        return $this->run($artistId, $runId, $this->answerKey($artistId, ''), $spacingMs, max(0, $pauseMs), $graceSeconds, refusable: false);
    }

    public function clearQueued(Uuid $artistId, ?Uuid $runId): void
    {
        $arguments = [$this->key('queued', $artistId), $runId?->toString() ?? ''];
        $this->redis->borrow(static fn (\Redis $redis): mixed => $redis->eval(self::CLEAR, $arguments, 1));
    }

    public function markAnswered(Uuid $artistId, string $musicbrainzId, int $ttlSeconds): void
    {
        $key = $this->answerKey($artistId, $musicbrainzId);
        $this->redis->borrow(static fn (\Redis $redis): mixed => $redis->setex($key, max(1, $ttlSeconds), '1'));
    }

    public function isAnswered(Uuid $artistId, string $musicbrainzId): bool
    {
        $key = $this->answerKey($artistId, $musicbrainzId);

        return $this->redis->borrow(static fn (\Redis $redis): bool => (int) $redis->exists($key) > 0);
    }

    public function markRunCancelled(Uuid $runId, int $ttlSeconds): void
    {
        $this->cancel($runId->toString(), max(1, $ttlSeconds));
    }

    public function isRunCancelled(Uuid $runId): bool
    {
        $key = $this->key('cancelled_run', $runId);

        return $this->redis->borrow(static fn (\Redis $redis): bool => (int) $redis->exists($key) > 0);
    }

    public function recordJobRun(string $jobId, Uuid $runId, int $ttlSeconds): void
    {
        $key = $this->key('job_run', $jobId);
        $this->redis->borrow(static fn (\Redis $redis): mixed => $redis->setex($key, max(1, $ttlSeconds), $runId->toString()));
    }

    public function hasQueuedWork(string $jobId): bool
    {
        $key = $this->key('job_run', $jobId);

        return $this->redis->borrow(static fn (\Redis $redis): bool => (int) $redis->exists($key) > 0);
    }

    public function cancelQueuedWork(string $jobId): bool
    {
        $key = $this->key('job_run', $jobId);
        [$runId, $ttl] = $this->redis->borrow(static fn (\Redis $redis): array => [$redis->get($key), (int) $redis->ttl($key)]);
        // Gone, or expiring in this second: the run's last sync was due a day ago.
        if (!is_string($runId) || $ttl < 1) {
            return false;
        }
        $this->cancel($runId, $ttl);

        return true;
    }

    /** Records the run cancelled and sets the shared due times back to now. */
    private function cancel(string $runId, int $ttlSeconds): void
    {
        $cancelled = $this->key('cancelled_run', $runId);
        $paces = [$this->paceKey(), $this->pausedPaceKey()];
        $this->redis->borrow(static function (\Redis $redis) use ($cancelled, $paces, $ttlSeconds): void {
            $redis->setex($cancelled, $ttlSeconds, '1');
            $redis->del($paces);
        });
    }

    private function run(Uuid $artistId, ?Uuid $runId, string $answerKey, int $spacingMs, int $pauseMs, int $graceSeconds, bool $refusable): int
    {
        $arguments = [
            $this->paceKey(),
            $this->key('queued', $artistId),
            $answerKey,
            $this->pausedPaceKey(),
            (string) max(0, $spacingMs),
            (string) $pauseMs,
            (string) max(1, $graceSeconds),
            $refusable ? '1' : '0',
            $runId?->toString() ?? '',
            $this->key('cancelled_run', ''),
        ];

        return $this->redis->borrow(static fn (\Redis $redis): int => (int) $redis->eval(self::RESERVE, $arguments, 4));
    }

    private function answerKey(Uuid $artistId, string $musicbrainzId): string
    {
        // Older answers did not include identity relationships needed by Person reconciliation.
        return sprintf('%s:profile-answered:%s:%s', $this->keyPrefix, $artistId->toString(), strtolower(trim($musicbrainzId)));
    }

    private function paceKey(): string
    {
        return $this->keyPrefix . ':pace';
    }

    private function pausedPaceKey(): string
    {
        return $this->keyPrefix . ':paused_pace';
    }

    private function key(string $kind, Uuid|string $id): string
    {
        return sprintf('%s:%s:%s', $this->keyPrefix, $kind, $id instanceof Uuid ? $id->toString() : $id);
    }
}

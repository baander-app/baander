<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Catalog;

use App\Catalog\Application\Port\QueuedArtistSyncsInterface;
use App\Shared\Application\Port\QueuedJobWorkInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * The artist sync marks and the shared due time in memory, on a clock the test moves. Entries keep
 * their time to live in seconds and nothing expires on its own; the shared due time is the latest
 * one reserved, as the Redis store keeps it.
 */
final class InMemoryQueuedArtistSyncs implements QueuedArtistSyncsInterface, QueuedJobWorkInterface
{
    /** Milliseconds on the store's clock. */
    public int $nowMs = 0;

    /** The latest due time reserved, in milliseconds on the store's clock; null when none is pending. */
    public ?int $latestDueMs = null;

    /** The latest due time a sync paused past that one reserved; null when none is pending. */
    public ?int $latestPausedDueMs = null;

    /** @var array<string, int> artist ID => TTL */
    public array $queued = [];

    /** @var array<string, string> artist ID => the run that queued it; none for a match or an import */
    public array $queuedByRun = [];

    /** @var array<string, int> "artist ID:MusicBrainz ID" => TTL */
    public array $answered = [];

    /** @var array<string, int> run ID => TTL */
    public array $cancelledRuns = [];

    /** @var array<string, array{string, int}> job ID => [run ID, TTL] */
    public array $jobRuns = [];

    public function reserve(Uuid $artistId, string $musicbrainzId, ?Uuid $runId, int $spacingMs, int $graceSeconds): ?int
    {
        $queued = isset($this->queued[$artistId->toString()])
            && !isset($this->cancelledRuns[$this->queuedByRun[$artistId->toString()] ?? '']);
        if ($queued || $this->isAnswered($artistId, $musicbrainzId)) {
            return null;
        }

        return $this->reserveAgain($artistId, $runId, 0, $spacingMs, $graceSeconds);
    }

    public function reserveAgain(Uuid $artistId, ?Uuid $runId, int $pauseMs, int $spacingMs, int $graceSeconds): int
    {
        $afterLatest = $this->latestDueMs === null ? $this->nowMs : $this->latestDueMs + $spacingMs;
        $paused = $this->nowMs + $pauseMs;
        if ($pauseMs > 0 && $paused > $afterLatest) {
            $due = $this->latestPausedDueMs = max($paused, ($this->latestPausedDueMs ?? 0) + $spacingMs);
        } else {
            $due = $this->latestDueMs = max($paused, $afterLatest);
        }
        $delay = $due - $this->nowMs;
        $this->queued[$artistId->toString()] = (int) ceil($delay / 1000) + $graceSeconds;
        $this->queuedByRun[$artistId->toString()] = $runId?->toString() ?? '';

        return $delay;
    }

    public function clearQueued(Uuid $artistId, ?Uuid $runId): void
    {
        if (($this->queuedByRun[$artistId->toString()] ?? '') === ($runId?->toString() ?? '')) {
            unset($this->queued[$artistId->toString()], $this->queuedByRun[$artistId->toString()]);
        }
    }

    public function markAnswered(Uuid $artistId, string $musicbrainzId, int $ttlSeconds): void
    {
        $this->answered[self::answerKey($artistId, $musicbrainzId)] = $ttlSeconds;
    }

    public function isAnswered(Uuid $artistId, string $musicbrainzId): bool
    {
        return isset($this->answered[self::answerKey($artistId, $musicbrainzId)]);
    }

    public function markRunCancelled(Uuid $runId, int $ttlSeconds): void
    {
        $this->cancelledRuns[$runId->toString()] = $ttlSeconds;
        $this->latestDueMs = null;
        $this->latestPausedDueMs = null;
    }

    public function isRunCancelled(Uuid $runId): bool
    {
        return isset($this->cancelledRuns[$runId->toString()]);
    }

    public function recordJobRun(string $jobId, Uuid $runId, int $ttlSeconds): void
    {
        $this->jobRuns[$jobId] = [$runId->toString(), $ttlSeconds];
    }

    public function hasQueuedWork(string $jobId): bool
    {
        return isset($this->jobRuns[$jobId]);
    }

    public function cancelQueuedWork(string $jobId): bool
    {
        if (!isset($this->jobRuns[$jobId])) {
            return false;
        }
        [$runId, $ttl] = $this->jobRuns[$jobId];
        $this->markRunCancelled(Uuid::fromString($runId), $ttl);

        return true;
    }

    private static function answerKey(Uuid $artistId, string $musicbrainzId): string
    {
        return $artistId->toString() . ':' . strtolower($musicbrainzId);
    }
}

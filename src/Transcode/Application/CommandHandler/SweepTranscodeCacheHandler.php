<?php

declare(strict_types=1);

namespace App\Transcode\Application\CommandHandler;

use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Command\SweepTranscodeCacheCommand;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Sweeps the transcode segment cache.
 *
 * Segments are now a persistent cache (seek-back hits cached files rather than
 * re-transcoding). Without cleanup the cache grows unbounded. This handler
 * implements two eviction policies, whichever triggers first:
 *
 *  - **TTL:** delete a video's entire cache directory when its newest file is
 *    older than the configured TTL. Eviction granularity is the whole
 *    video directory, not individual segments — a video's segments across
 *    tiers form an atomic cache unit.
 *  - **LRU size budget:** when the total cache exceeds the size budget, evict
 *    the least-recently-accessed video directories first (by newest-file
 *    mtime) until under budget.
 *
 * Safety: a video directory is never swept while it is in active use.
 * "In use" means either (a) the video has a job that is still pending or
 * in-progress, or (b) a viewer has a session that was updated within the
 * active-playback window (default 70 min: a paused player renews its session's
 * sign of life once an hour when it signs its stream URL, so the window outlasts
 * one renewal).
 *
 * The audio renditions of songs, books and episodes share the size budget. Their cache unit is
 * the directory of one song or file (all formats and bitrates), reported as
 * `audio-renditions/<track>`. A book is heard over weeks, so the TTL of these units is at least 14
 * days, counted from their last use: delivery records it as the access time of the finished file.
 * A unit counts as active while an encoder has written a partial rendition within the
 * active-playback window.
 *
 * A disc menu session's files, reported as `disc-menus/<session>`, are no cache:
 * a worker removes them when the session ends, and the sweep removes those a
 * worker left behind when it died, once no worker can run the session again.
 * Neither the TTL nor the size budget applies to them. Files the sweep cannot measure or remove
 * stay, are logged, and are named in the result; the next sweep tries them again.
 *
 * Other services keep directories in the same storage root: the offline downloads (`downloads`),
 * encoder qualification, QoL state, subtitle assets and timeline previews. They are no cache units,
 * so the sweep neither counts them toward the size budget nor removes them, and the result names
 * none of them. Any other child directory whose name is no UUID counts toward the budget but stays.
 *
 * The sweep also fails each disc menu or title whose worker stopped renewing its lease, as its
 * player's next read would, and then deletes the disc menu sessions that failed or closed more
 * than a day ago, so a session it fails goes a day later. Both work a batch per statement, so
 * each batch commits on its own and holds its rows' locks only while it runs. A dry run fails
 * and deletes none.
 */
final class SweepTranscodeCacheHandler
{
    /** Default TTL before an idle cache directory is swept (hours). */
    public const int DEFAULT_TTL_HOURS = 24;

    /** An audio rendition stays this long after its last use, whatever the TTL. */
    public const int AUDIO_RENDITION_TTL_HOURS = 336;

    /** Default cache size budget in gigabytes. */
    public const float DEFAULT_MAX_GB = 50.0;

    /**
     * Window during which a session update counts as "viewer actively watching" (seconds). It outlasts
     * the hourly sign of life of a paused player, so a paused film's cache survives the daily sweep.
     */
    public const int DEFAULT_ACTIVE_WINDOW_SECONDS = 4200;

    /** Prefix of the reported name of a track's audio rendition directory. */
    public const string AUDIO_RENDITION_UNIT_PREFIX = 'audio-renditions/';

    /** Prefix of the reported name of a disc menu session's files. */
    public const string DISC_MENU_UNIT_PREFIX = 'disc-menus/';

    public const int DISC_MENU_SESSION_BATCH = 1000;

    /** Failed units the scheduled run's outcome names; it counts the others. */
    private const int NAMED_FAILURES = 5;

    public function __construct(
        private readonly TranscodeStoragePortInterface $storage,
        private readonly TranscodeJobPortInterface $jobPort,
        private readonly TranscodeSessionPortInterface $sessionPort,
        private readonly DiscMenuFilesInterface $discMenuFiles,
        private readonly DiscMenuSessionStoreInterface $discMenuSessions,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The scheduled sweep. The scheduler records a handler's string result as the run's outcome.
     */
    #[AsMessageHandler]
    public function __invoke(SweepTranscodeCacheCommand $command): string
    {
        $result = $this->sweep(['ttl_hours' => $command->ttlHours, 'max_gb' => (float) $command->maxGb]);

        $outcome = sprintf(
            'Deleted %d cache units and freed %d bytes; kept %d, %d of them in use; %d bytes remain.',
            $result->deletedCount(),
            $result->bytesFreed,
            count($result->retainedDirectories),
            count($result->skippedActive),
            $result->totalCacheBytesAfter,
        );
        $failed = count($result->failedDirectories);
        if ($failed > 0) {
            // The outcome is one stored line, so it names the first few and counts the rest.
            $named = array_slice($result->failedDirectories, 0, self::NAMED_FAILURES);
            $outcome .= sprintf(
                ' Could not measure or remove %d: %s%s.',
                $failed,
                implode(', ', $named),
                $failed > count($named) ? sprintf(' and %d more', $failed - count($named)) : '',
            );
        }
        if ($result->deletedDiscMenuSessions > 0) {
            $outcome .= ' ' . $result->describeDeletedDiscMenuSessions();
        }

        return $outcome;
    }

    /**
     * @param array{ttl_hours?: int, max_gb?: float, dry_run?: bool, active_window_seconds?: int} $options
     */
    public function sweep(array $options = []): SweepTranscodeCacheResult
    {
        $ttlHours = $options['ttl_hours'] ?? self::DEFAULT_TTL_HOURS;
        $maxGb = $options['max_gb'] ?? self::DEFAULT_MAX_GB;
        $dryRun = $options['dry_run'] ?? false;
        $activeWindow = $options['active_window_seconds'] ?? self::DEFAULT_ACTIVE_WINDOW_SECONDS;

        $maxBytes = (int) round($maxGb * 1024 * 1024 * 1024);
        $ttlCutoff = (new DateTimeImmutable())->modify(sprintf('-%d hours', $ttlHours));
        $audioTtlHours = max($ttlHours, self::AUDIO_RENDITION_TTL_HOURS);
        $audioCutoff = (new DateTimeImmutable())->modify(sprintf('-%d hours', $audioTtlHours));
        $activeCutoff = (new DateTimeImmutable())->modify(sprintf('-%d seconds', $activeWindow));

        // Cache units: each video directory, then each track's audio renditions.
        $directories = [];
        $active = [];
        foreach ($this->storage->getVideoDirectories() as $videoId) {
            $directories[$videoId] = $this->storage->getBasePath() . '/' . $videoId;
            $active[$videoId] = fn (): bool => $this->isVideoActive($videoId, $activeCutoff);
        }
        foreach ($this->storage->getAudioRenditionDirectories() as $trackKey) {
            $unit = self::AUDIO_RENDITION_UNIT_PREFIX . $trackKey;
            $directories[$unit] = $this->storage->resolveAudioRenditionDirectory($trackKey);
            $active[$unit] = fn (): bool => $this->storage->hasUnexpiredRetention($directories[$unit])
                || $this->storage->isAudioRenditionEncodingSince($trackKey, $activeCutoff);
        }
        // PHP turns numeric-string keys into ints, so cast the units back to strings.
        $units = array_map(strval(...), array_keys($directories));

        // Keyed sets of units, in the order they were added.
        $deleted = [];
        $retained = [];
        $skippedActive = [];
        $bytesFreed = 0;

        $dirSize = [];
        $lastUse = [];
        $totalBytes = 0;

        // A disc wrote these files, so one session's tree that cannot be measured or removed must
        // not keep the others or the cache units; the next sweep tries it again.
        $failed = [];
        foreach ($this->discMenuSessionsOnDisk() as $unit => [$sessionId, $inUse]) {
            $step = 'measure';
            try {
                $size = $this->discMenuFiles->bytes($sessionId);
                $dirSize[$unit] = $size;
                if ($inUse) {
                    $totalBytes += $size;
                    $skippedActive[] = $unit;
                    $retained[$unit] = true;
                    continue;
                }
                $step = 'remove';
                if (!$dryRun) {
                    $this->discMenuFiles->remove($sessionId);
                }
            } catch (Throwable $failure) {
                $failed[] = $unit;
                $retained[$unit] = true;
                $totalBytes += $dirSize[$unit] ?? 0;
                $this->logger->error('Cache sweep: could not {step} the disc menu files {directory}.', [
                    'step' => $step,
                    'directory' => $unit,
                    'exception' => $failure,
                ]);
                continue;
            }
            $deleted[$unit] = true;
            $bytesFreed += $size;
            $this->logDeletion($unit, $size, $dryRun);
        }

        // First pass: classify each cache directory.
        foreach ($units as $unit) {
            $dir = $directories[$unit];
            $size = $this->storage->getDirectorySize($dir);
            $dirSize[$unit] = $size;
            $totalBytes += $size;
            $isAudio = str_starts_with($unit, self::AUDIO_RENDITION_UNIT_PREFIX);
            $lastUse[$unit] = $this->newestFileTime($dir, $isAudio);

            // Never sweep active content.
            if ($active[$unit]()) {
                $skippedActive[] = $unit;
                $retained[$unit] = true;
                $this->logger->debug('Cache sweep: skipping active cache directory {directory}.', ['directory' => $unit]);
                continue;
            }

            // TTL: delete if the unit was last used before the TTL cutoff.
            if ($lastUse[$unit] !== null && (new DateTimeImmutable('@' . $lastUse[$unit])) < ($isAudio ? $audioCutoff : $ttlCutoff)) {
                if ($this->deleteDirectory($unit, $dir, $size, $dryRun, $deleted, $bytesFreed)) {
                    $totalBytes -= $size;
                }
                continue;
            }
        }

        $alreadySkipped = array_flip($skippedActive);

        // LRU size budget: if still over budget, evict oldest-accessed
        // non-active directories (by newest-file mtime) until under budget.
        if ($totalBytes > $maxBytes) {
            $evictionCandidates = [];
            foreach ($units as $unit) {
                if (isset($deleted[$unit]) || isset($alreadySkipped[$unit])) {
                    continue;
                }
                $evictionCandidates[] = $unit;
            }

            usort(
                $evictionCandidates,
                static fn (string $a, string $b) => ($lastUse[$a] ?? 0) <=> ($lastUse[$b] ?? 0),
            );

            foreach ($evictionCandidates as $unit) {
                if ($totalBytes <= $maxBytes) {
                    break;
                }
                $size = $dirSize[$unit];
                $dir = $directories[$unit];
                if ($this->deleteDirectory($unit, $dir, $size, $dryRun, $deleted, $bytesFreed)) {
                    $totalBytes -= $size;
                }
            }
        }

        foreach ($units as $unit) {
            if (!isset($deleted[$unit])) {
                $retained[$unit] = true;
            }
        }

        // After the file passes, so a failing statement fails the run without stopping the cleanup on
        // disk. A lapsed or final session retains no files, so the order changes nothing those passes
        // decide.
        $deletedDiscMenuSessions = 0;
        if (!$dryRun) {
            $this->failLapsedDiscMenuSessions();
            $deletedDiscMenuSessions = $this->deleteEndedDiscMenuSessions();
        }

        return new SweepTranscodeCacheResult(
            // PHP turns numeric-string keys into ints, so cast the units back to strings.
            deletedDirectories: array_map(strval(...), array_keys($deleted)),
            retainedDirectories: array_map(strval(...), array_keys($retained)),
            skippedActive: $skippedActive,
            bytesFreed: $bytesFreed,
            totalCacheBytesBefore: array_sum($dirSize),
            totalCacheBytesAfter: $totalBytes,
            dryRun: $dryRun,
            failedDirectories: $failed,
            deletedDiscMenuSessions: $deletedDiscMenuSessions,
        );
    }

    private function failLapsedDiscMenuSessions(): void
    {
        do {
            $batch = $this->discMenuSessions->failLapsedSessions(self::DISC_MENU_SESSION_BATCH);
        } while ($batch === self::DISC_MENU_SESSION_BATCH);
    }

    private function deleteEndedDiscMenuSessions(): int
    {
        $deleted = 0;
        do {
            $batch = $this->discMenuSessions->deleteFinal(self::DISC_MENU_SESSION_BATCH);
            $deleted += $batch;
        } while ($batch === self::DISC_MENU_SESSION_BATCH);

        return $deleted;
    }

    /**
     * The disc menu sessions with files on disk by reported unit, each with whether a worker
     * may still write them. The files are listed before the sessions are looked up: a session
     * exists before its files, so every listed session that still exists is found.
     *
     * @return array<string, array{Uuid, bool}>
     */
    private function discMenuSessionsOnDisk(): array
    {
        $onDisk = $this->discMenuFiles->sessionIds();
        if ($onDisk === []) {
            return [];
        }
        $inUse = $this->discMenuSessions->retainingFiles($onDisk)
            |> (static fn (array $ids): array => array_map(static fn (Uuid $id): string => $id->toString(), $ids))
            |> array_flip(...);
        $units = [];
        foreach ($onDisk as $sessionId) {
            $units[self::DISC_MENU_UNIT_PREFIX . $sessionId->toString()] = [$sessionId, isset($inUse[$sessionId->toString()])];
        }

        return $units;
    }

    /**
     * Has the video got a job that is still encoding, or a session touched
     * within the active-playback window?
     */
    private function isVideoActive(string $videoId, DateTimeImmutable $activeCutoff): bool
    {
        if ($this->storage->hasUnexpiredRetention($this->storage->getBasePath() . '/' . $videoId)) {
            return true;
        }
        try {
            $uuid = Uuid::fromString($videoId);
        } catch (Throwable) {
            // Not a UUID-shaped directory — leave it alone, treat as retained.
            return true;
        }

        foreach ($this->jobPort->findActiveByVideo($uuid) as $job) {
            $status = $job->getStatus();
            // (a) a job still encoding is always active.
            if ($status === TranscodeStatus::Pending || $status === TranscodeStatus::InProgress) {
                return true;
            }

            // (b) a session updated within the active window means someone is watching.
            foreach ($this->sessionPort->findByJob($job->getId()) as $session) {
                if ($session->getUpdatedAt() >= $activeCutoff) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The time of the newest file in a directory tree, or null when the tree is empty.
     *
     * @param bool $countsAccess whether a later access to a file counts as well as its modification
     */
    private function newestFileTime(string $dir, bool $countsAccess): ?int
    {
        if (!is_dir($dir)) {
            return null;
        }

        $newest = null;
        $it = new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS);
        $files = new \RecursiveIteratorIterator($it);

        foreach ($files as $file) {
            if (!$file->isLink() && $file->isFile()) {
                $time = $countsAccess ? max($file->getMTime(), $file->getATime()) : $file->getMTime();
                if ($newest === null || $time > $newest) {
                    $newest = $time;
                }
            }
        }

        return $newest;
    }

    /** @param array<int|string, true> $deleted */
    private function deleteDirectory(
        string $unit,
        string $dir,
        int $size,
        bool $dryRun,
        array &$deleted,
        int &$bytesFreed,
    ): bool {
        if (!$dryRun && !$this->storage->deleteIfUnretained($dir)) {
            return false;
        }
        $deleted[$unit] = true;
        $bytesFreed += $size;
        $this->logDeletion($unit, $size, $dryRun);

        return true;
    }

    private function logDeletion(string $unit, int $size, bool $dryRun): void
    {
        $this->logger->debug('Cache sweep: {action} cache directory {directory} ({bytes} bytes).', [
            'action' => $dryRun ? 'would delete' : 'deleted',
            'directory' => $unit,
            'bytes' => $size,
        ]);
    }
}

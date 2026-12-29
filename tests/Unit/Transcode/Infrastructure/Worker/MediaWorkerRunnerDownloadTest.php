<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkItem;
use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Closure;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Download work runs in media children on video slots that live work leaves free, and the runner
 * takes such a slot back by telling the child to yield on its slot channel. While a live start waits
 * for its first picture, the runner tells the other download children to hold their work. The
 * children here record their launch and each line they read, with the time they read it; a download
 * child exits once it reads a yield, with the exit code its plan names, and any child exits on its
 * release file.
 */
final class MediaWorkerRunnerDownloadTest extends TestCase
{
    private const float SETTLE_SECONDS = 0.3;

    private string $directory;
    private InMemoryMediaSlotRecord $record;

    protected function setUp(): void
    {
        $this->record = new InMemoryMediaSlotRecord();
        $this->directory = sys_get_temp_dir() . '/baander-media-downloads-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/child.php', <<<'PHP'
            <?php
            $launch = [$argv[1], $argv[2], getenv('BAANDER_NATIVE_CLIENT_ID'), getenv('BAANDER_NATIVE_CLIENT_GENERATION'), getenv('BAANDER_MEDIA_SLOT_CHANNEL')];
            file_put_contents(__DIR__ . '/launches', json_encode($launch) . "\n", FILE_APPEND | LOCK_EX);
            $deadline = microtime(true) + 10;
            $channel = $argv[1] === 'download' ? fopen('php://fd/4', 'r') : null;
            if ($channel !== null) {
                stream_set_blocking($channel, false);
            }
            $read = '';
            while (!is_file(__DIR__ . '/release-' . $argv[2]) && microtime(true) < $deadline) {
                if ($channel !== null) {
                    $read .= (string) fread($channel, 256);
                    while (($newline = strpos($read, "\n")) !== false) {
                        $line = substr($read, 0, $newline + 1);
                        $read = substr($read, $newline + 1);
                        file_put_contents(__DIR__ . '/told-' . $argv[2], $line, FILE_APPEND | LOCK_EX);
                        file_put_contents(__DIR__ . '/told-at-' . $argv[2], json_encode([trim($line), microtime(true)]) . "\n", FILE_APPEND | LOCK_EX);
                        if (str_starts_with($line, 'yield ')) {
                            $exit = __DIR__ . '/exit-' . $argv[2];
                            exit(is_file($exit) ? (int) file_get_contents($exit) : 0);
                        }
                    }
                }
                usleep(10000);
            }
            PHP);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testALiveStartTakesTheSlotOfTheDownloadOnTheLastVideoSlot(): void
    {
        $download = Uuid::generate()->toString();
        $job = self::videoJob();
        // The start comes once the download runs; its row is pending until its own child launched.
        $video = $this->videoJobs(fn (): array => $this->launched('download') && !$this->launched('video') ? [$job] : []);

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $video,
            $this->downloads(static fn (): array => [new DownloadWorkItem($download)], 1),
            2,
        );

        self::assertSame(
            [['download', $download, 'media-video-0', '1', '4'], ['video', $job->jobId->toString(), 'media-video-0', '2', false]],
            $this->launches(),
        );
        self::assertSame("yield live_playback\n", $this->told($download));
    }

    public function testEveryTierOfAStartTakesAFreeOrADownloadHeldSlotAndEachDownloadYieldsOnce(): void
    {
        $downloads = [new DownloadWorkItem(Uuid::generate()->toString()), new DownloadWorkItem(Uuid::generate()->toString())];
        $tiers = [self::videoJob(), self::videoJob(), self::videoJob()];
        $video = $this->videoJobs(fn (): array => count($this->launchesOf('download')) === 2 ? $this->notLaunchedJobs($tiers) : []);

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 3, audioEncoderSlots: 0),
            $video,
            $this->downloads(fn (): array => $this->notLaunched($downloads), 2),
            5,
        );

        $videoLaunches = $this->launchesOf('video');
        self::assertCount(3, $videoLaunches, 'Every tier is launched.');
        foreach ($downloads as $download) {
            self::assertSame("yield live_playback\n", $this->told($download->key), 'Each download yields one time.');
        }
        self::assertCount(2, $this->launchesOf('download'), 'No download is admitted again while the tiers run.');
    }

    public function testALiveStartOnAFreeSlotHoldsTheRunningDownloadUntilTheStartIsReady(): void
    {
        $download = Uuid::generate()->toString();
        $job = self::videoJob();
        $readyAt = null;
        // The start comes once the download runs; its child's runtime reads ready half a second after the launch.
        $video = $this->videoJobs(function () use ($job, &$readyAt): array {
            if (!$this->launched('download')) {
                return [];
            }
            if (!$this->launched('video')) {
                return [$job];
            }
            $readyAt ??= microtime(true) + 0.5;

            return [self::videoJob($job, microtime(true) >= $readyAt ? 'ready' : 'accepted')];
        });

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $video,
            $this->downloads(fn (): array => $this->launched('download') ? [] : [new DownloadWorkItem($download)], 1),
            2,
            until: fn (): bool => $this->toldAt($download, 'release') !== null,
        );

        self::assertSame("hold\nrelease\n", $this->told($download));
        self::assertGreaterThanOrEqual($readyAt, $this->toldAt($download, 'release'), 'The hold lasts until the start is ready.');
        self::assertLessThan(1.5, $this->toldAt($download, 'release') - $this->toldAt($download, 'hold'), 'The start\'s readiness, not the bound, ends the hold.');
    }

    public function testAHoldEndsAtItsBoundWhenTheStartNeverBecomesReadyAndTheStartDoesNotHoldAgain(): void
    {
        $download = Uuid::generate()->toString();
        $job = self::videoJob();
        $video = $this->videoJobs(function () use ($job): array {
            if (!$this->launched('download')) {
                return [];
            }

            return [$this->launched('video') ? self::videoJob($job, 'accepted') : $job];
        });
        $releasedAt = null;

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $video,
            $this->downloads(fn (): array => $this->launched('download') ? [] : [new DownloadWorkItem($download)], 1),
            2,
            until: function () use ($download, &$releasedAt): bool {
                $releasedAt ??= $this->toldAt($download, 'release');

                return $releasedAt !== null && microtime(true) - $releasedAt >= 0.6;
            },
            holdSeconds: 0.6,
        );

        self::assertSame("hold\nrelease\n", $this->told($download), 'A start past its bound holds no more.');
        // The process notes the hold when it reads it, which on a busy host is after the bound began.
        self::assertGreaterThanOrEqual(0.4, $this->toldAt($download, 'release') - $this->toldAt($download, 'hold'));
    }

    public function testStartsCloseTogetherHoldTheDownloadUntilTheLastOfThemIsReady(): void
    {
        $download = Uuid::generate()->toString();
        $first = self::videoJob();
        $second = self::videoJob();
        $from = null;
        $secondReadyAt = null;
        // The second start comes 0.3 s after the first; the first is ready at 0.6 s and the second at 1.2 s.
        $video = $this->videoJobs(function () use ($first, $second, &$from, &$secondReadyAt): array {
            if (!$this->launched('download')) {
                return [];
            }
            $from ??= microtime(true);
            $elapsed = microtime(true) - $from;
            $jobs = [self::videoJob($first, $elapsed >= 0.6 ? 'ready' : 'accepted')];
            if ($elapsed >= 0.3) {
                $secondReadyAt = $from + 1.2;
                $jobs[] = self::videoJob($second, $elapsed >= 1.2 ? 'ready' : 'accepted');
            }

            return $jobs;
        });

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 3, audioEncoderSlots: 0),
            $video,
            $this->downloads(fn (): array => $this->launched('download') ? [] : [new DownloadWorkItem($download)], 1),
            1,
            until: fn (): bool => $this->toldAt($download, 'release') !== null,
        );

        self::assertSame("hold\nhold\nrelease\n", $this->told($download), 'Each start renews the hold, and one release ends it.');
        self::assertGreaterThanOrEqual($secondReadyAt, $this->toldAt($download, 'release'));
    }

    public function testOnTheLastSlotTheLatestDownloadYieldsAndTheOtherHolds(): void
    {
        $downloads = [new DownloadWorkItem(Uuid::generate()->toString()), new DownloadWorkItem(Uuid::generate()->toString())];
        $job = self::videoJob();
        $video = $this->videoJobs(fn (): array => match (true) {
            count($this->launchesOf('download')) < 2 => [],
            !$this->launched('video') => [$job],
            default => [self::videoJob($job, 'ready')],
        });

        $keys = array_column($downloads, 'key');
        $released = fn (): bool => array_any($keys, fn (string $key): bool => $this->toldAt($key, 'release') !== null);

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $video,
            $this->downloads(fn (): array => $this->notLaunched($downloads), 2),
            3,
            until: $released,
        );

        self::assertSame($job->jobId->toString(), $this->launchesOf('video')[0][1] ?? null);
        $told = array_map($this->told(...), $keys);
        sort($told);
        self::assertSame(["hold\nrelease\n", "yield live_playback\n"], $told, 'One download yields as before, and the other holds until the start is ready.');
    }

    public function testADownloadWaitsForTheQuietPeriodAfterLiveWorkWasPending(): void
    {
        $download = Uuid::generate()->toString();
        $job = self::videoJob();
        $video = $this->videoJobs(fn (): array => $this->launched('video') ? [] : [$job]);
        $times = [];

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $video,
            $this->downloads(fn (): array => $this->launched('download') ? [] : [new DownloadWorkItem($download)], 1),
            2,
            function () use (&$times): void {
                // The quiet period runs from the step that finds the video waiting, before its process shows itself.
                $times['before'] ??= microtime(true);
                foreach (['video', 'download'] as $kind) {
                    if ($this->launched($kind)) {
                        $times[$kind] ??= microtime(true);
                    }
                }
            },
            quietSeconds: 0.6,
        );

        self::assertSame(['video', 'download'], array_column($this->launches(), 0));
        self::assertGreaterThanOrEqual(0.6, $times['download'] - $times['before'], 'The download waits out the quiet period.');
    }

    public function testASlotThatFreesWhileLiveWorkWaitsGoesToTheLiveWork(): void
    {
        $download = Uuid::generate()->toString();
        $running = self::videoJob();
        $waiting = self::videoJob();
        // Both start at once on one slot: the second waits for the first to end.
        $video = $this->videoJobs(fn (): array => match (count($this->launchesOf('video'))) {
            0 => [$running, $waiting],
            1 => [$waiting],
            default => [],
        });

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $video,
            $this->downloads(static fn (): array => [new DownloadWorkItem($download)], 1),
            2,
            function () use ($running): void {
                if ($this->launched('video')) {
                    touch($this->directory . '/release-' . $running->jobId->toString());
                }
            },
        );

        self::assertSame(
            [['video', $running->jobId->toString(), 'media-video-0', '1', false], ['video', $waiting->jobId->toString(), 'media-video-0', '2', false]],
            $this->launches(),
        );
    }

    public function testTheDownloadSlotLimitBoundsDownloadsAndTheVideoSlotsBoundTheLimit(): void
    {
        $items = static fn (): array => array_map(static fn (): DownloadWorkItem => new DownloadWorkItem(Uuid::generate()->toString()), range(1, 10));
        $few = $items();
        $this->runUntilSettled(new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 0), $this->videoJobs(static fn (): array => []), $this->downloads(fn (): array => $this->notLaunched($few), 2), 2);
        self::assertCount(2, $this->launchesOf('download'), 'A limit of 2 runs two on 8 slots.');

        new Filesystem()->remove($this->directory . '/launches');
        $many = $items();
        $this->runUntilSettled(new DeploymentProfile(videoEncoderSlots: 8, audioEncoderSlots: 0), $this->videoJobs(static fn (): array => []), $this->downloads(fn (): array => $this->notLaunched($many), 9), 8);
        self::assertCount(8, $this->launchesOf('download'), 'A limit of 9 runs at most the 8 video slots.');
    }

    public function testAnEstimateTakesADownloadsSlotWhenDownloadsFillTheLimit(): void
    {
        $download = Uuid::generate()->toString();
        $estimate = Uuid::generate()->toString();

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 4, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->downloads(fn (): array => $this->launched('download')
                ? $this->notLaunched([new DownloadWorkItem($estimate, estimate: true)])
                : [new DownloadWorkItem($download)], 1),
            2,
        );

        self::assertSame("yield estimate\n", $this->told($download));
        self::assertSame([$download, $estimate], array_column($this->launches(), 1), 'The estimate runs once the download gave its slot back.');
    }

    public function testADownloadChildThatFailsDemandsContainment(): void
    {
        $download = Uuid::generate()->toString();
        $job = self::videoJob();
        file_put_contents($this->directory . '/exit-' . $download, '1');

        $this->expectExceptionMessage('deployment containment is required');
        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(fn (): array => $this->launched('download') ? [$job] : []),
            $this->downloads(static fn (): array => [new DownloadWorkItem($download)], 1),
            3,
        );
    }

    public function testARemuxDeploymentRunsNoDownloads(): void
    {
        $downloads = $this->createMock(DownloadWorkSourceInterface::class);
        $downloads->expects(self::atMost(1))->method('claimable')->with(1)->willReturn([]);

        $this->runUntilSettled(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2), $this->videoJobs(static fn (): array => []), $downloads, 0);

        self::assertSame([], $this->launches());
    }

    public function testTheSlotRecordHoldsADownloadChildOnItsVideoSlot(): void
    {
        $download = Uuid::generate()->toString();

        $this->runUntilSettled(
            new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0),
            $this->videoJobs(static fn (): array => []),
            $this->downloads(static fn (): array => [new DownloadWorkItem($download)], 1),
            1,
        );

        self::assertSame([['download', $download, null, 'media-video-0', 1]], $this->record->write(0));
    }

    /**
     * Runs until the expected launches were recorded and stayed unchanged for the settle period, or
     * until the given condition holds.
     *
     * @param Closure(): void|null $onPoll
     * @param Closure(): bool|null $until
     */
    private function runUntilSettled(
        DeploymentProfile $profile,
        TranscodeExecutionOwnershipPort $video,
        DownloadWorkSourceInterface $downloads,
        int $expectedLaunches,
        ?Closure $onPoll = null,
        float $quietSeconds = 0.0,
        ?Closure $until = null,
        float $holdSeconds = MediaWorkerRunner::DOWNLOAD_HOLD_SECONDS,
    ): void {
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $deadline = microtime(true) + 5;
        $settledFrom = null;
        try {
            new MediaWorkerRunner(
                $video,
                $audio,
                $this->createStub(DiscMenuSessionStoreInterface::class),
                $downloads,
                $this->createStub(PagePictureBatchesInterface::class),
                $this->createStub(MediaWorkerAuthorityInterface::class),
                $this->record,
                $profile,
                $this->directory . '/child.php',
                downloadQuietSeconds: $quietSeconds,
                downloadHoldSeconds: $holdSeconds,
            )->run(
                function () use ($onPoll, $expectedLaunches, $deadline, $until, &$settledFrom): bool {
                    $onPoll?->__invoke();
                    if ($until !== null) {
                        return $until() || microtime(true) >= $deadline;
                    }
                    if (count($this->launches()) >= $expectedLaunches) {
                        $settledFrom ??= microtime(true);
                    }

                    return ($settledFrom !== null && microtime(true) - $settledFrom >= self::SETTLE_SECONDS) || microtime(true) >= $deadline;
                },
            );
        } finally {
            $this->releaseAll();
        }
    }

    private function releaseAll(): void
    {
        foreach ($this->launches() as $launch) {
            touch($this->directory . '/release-' . $launch[1]);
        }
    }

    /**
     * @param Closure(): list<DownloadWorkItem> $claimable
     */
    private function downloads(Closure $claimable, int $limit): DownloadWorkSourceInterface
    {
        $downloads = $this->createStub(DownloadWorkSourceInterface::class);
        $downloads->method('claimable')->willReturnCallback(static fn (): array => $claimable());
        $downloads->method('slotLimit')->willReturnCallback(static fn (int $videoSlots): int => $limit);

        return $downloads;
    }

    /** @param Closure(): list<TranscodeRuntimeSnapshot> $pending */
    private function videoJobs(Closure $pending): TranscodeExecutionOwnershipPort
    {
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(static fn (): array => $pending());

        return $video;
    }

    /**
     * @param list<DownloadWorkItem> $items
     * @return list<DownloadWorkItem>
     */
    private function notLaunched(array $items): array
    {
        $launched = array_column($this->launches(), 1);

        return array_values(array_filter($items, static fn (DownloadWorkItem $item): bool => !in_array($item->key, $launched, true)));
    }

    /**
     * @param list<TranscodeRuntimeSnapshot> $jobs
     * @return list<TranscodeRuntimeSnapshot>
     */
    private function notLaunchedJobs(array $jobs): array
    {
        $launched = array_column($this->launches(), 1);

        return array_values(array_filter($jobs, static fn (TranscodeRuntimeSnapshot $job): bool => !in_array($job->jobId->toString(), $launched, true)));
    }

    private function launched(string $kind): bool
    {
        return $this->launchesOf($kind) !== [];
    }

    /** @return list<array{string, string, string, string, string|false}> */
    private function launchesOf(string $kind): array
    {
        return array_values(array_filter($this->launches(), static fn (array $launch): bool => $launch[0] === $kind));
    }

    /** @return list<array{string, string, string, string, string|false}> kind, key, native client, generation and slot channel of each launch, in order */
    private function launches(): array
    {
        $log = $this->directory . '/launches';
        if (!is_file($log)) {
            return [];
        }

        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($log, FILE_IGNORE_NEW_LINES) ?: []);
    }

    /** What the download child read on its slot channel. */
    private function told(string $key): ?string
    {
        $told = $this->directory . '/told-' . $key;

        return is_file($told) ? (string) file_get_contents($told) : null;
    }

    /** When the download child read the given line last, or null when it never read it. */
    private function toldAt(string $key, string $line): ?float
    {
        $told = $this->directory . '/told-at-' . $key;
        $lines = is_file($told) ? file($told, FILE_IGNORE_NEW_LINES) : [];
        $at = null;
        foreach ($lines ?: [] as $entry) {
            [$read, $time] = json_decode($entry, true, flags: JSON_THROW_ON_ERROR);
            $at = $read === $line ? $time : $at;
        }

        return $at;
    }

    /** A pending start, or the given start's runtime with another outcome. */
    private static function videoJob(?TranscodeRuntimeSnapshot $job = null, string $outcome = 'pending'): TranscodeRuntimeSnapshot
    {
        return new TranscodeRuntimeSnapshot(
            $job->jobId ?? Uuid::generate(),
            $job->sessionId ?? Uuid::generate(),
            'request',
            new DesiredTranscodeState(AudioProfile::streamingStereo()),
            1,
            0,
            0,
            $outcome,
            null,
            null,
            ownershipLive: $outcome !== 'pending',
        );
    }
}

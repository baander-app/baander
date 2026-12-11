<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Infrastructure\Swoole;

use App\QoL\Domain\ValueObject\EncoderWork;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Tests\Support\PublishedPresentationFixture;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\SegmentAvailabilityInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\Exception\FFmpegProcessFailedException;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\CopyAudioConversion;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Swoole\ProcessSpawnerInterface;
use App\Transcode\Infrastructure\Swoole\TranscodeStreamManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for TranscodeStreamManager lifecycle and concurrency enforcement.
 *
 * Uses a StubSpawner that records calls without spawning real FFmpeg, so
 * the tests are fast and hermetic.
 */
final class TranscodeStreamManagerTest extends TestCase
{
    private SegmentAvailabilityInterface $availability;
    private TranscodeStoragePortInterface $storage;
    private SegmentEncoder $segmentEncoder;
    private StubSpawner $spawner;
    private TranscodeStreamManager $manager;

    protected function setUp(): void
    {
        $this->availability = $this->createStub(SegmentAvailabilityInterface::class);
        $this->storage = $this->createStub(TranscodeStoragePortInterface::class);

        // SegmentEncoder is final — create a real instance with stub deps
        $ffmpeg = $this->createStub(FFmpegPortInterface::class);
        $encoderStorage = $this->createStub(TranscodeStoragePortInterface::class);
        $this->segmentEncoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), ffmpeg: $ffmpeg, storage: $encoderStorage, encoderProfile: EncoderProfile::software('libx265'));

        // Storage returns a temp dir for resolveJobDirectory
        $this->storage->method('resolveJobDirectory')->willReturnCallback(
            fn () => sys_get_temp_dir() . '/stream-test-' . uniqid('', true),
        );

        $this->spawner = new StubSpawner();

        $this->manager = $this->createTranscodeStreamManagerFixture();
    }

    private function createTranscodeStreamManagerFixture(): TranscodeStreamManager
    {
        $fixture = new TranscodeStreamManager(
            availability: $this->availability,
            storage: $this->storage,
            segmentEncoder: $this->segmentEncoder,
            logger: new NullLogger(),
            spawner: $this->spawner,
            maxConcurrentStreams: 3,
        );
        return $fixture;
    }

    public function testStartStreamSpawnsProcessAndReturnsOutputDir(): void
    {
        $job = $this->makeJob();

        $outputDir = $this->manager->startStream(
            $job,
            VideoSourceInput::file('/videos/source.mkv'),
            QualityTier::p720(),
            'scale=-2:720',
        );

        self::assertNotEmpty($outputDir);
        self::assertTrue($this->manager->isStreaming($job->getId()));
        self::assertSame(1, $this->spawner->spawnCount);
    }

    public function testSourceAudioOrdinalReachesEncoderMapping(): void
    {
        $this->manager->startStream($this->makeJob(), VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', audioStreamOrdinal: 1);
        self::assertContains('1:a:1', $this->spawner->lastCommand);
        self::assertNotContains('1:a:0', $this->spawner->lastCommand);
    }

    public function testTheSessionsAacImplementationReachesTheSpawnedCommand(): void
    {
        $this->manager->startStream($this->makeJob(), VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', audioStreamOrdinal: 1,
            aacImplementation: AacImplementation::FdkAac, sourceAudioCodec: 'aac');
        $command = $this->spawner->lastCommand;
        self::assertSame('libfdk_aac', $command[array_search('-c:a:1', $command, true) + 1]);
        self::assertSame('libfdk_aac', $command[array_search('-c:a', $command, true) + 1]);
    }

    public function testOpaqueNativeAttemptCarriesNoLocalProcessDescriptors(): void
    {
        $this->manager->startStream($this->makeJob(), VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        self::assertSame('attempt-1', $this->spawner->lastHandle);
    }

    public function testADiscTitleEncodeOpensTheTitleForVideoAndAudioUnderConfinement(): void
    {
        $outputDir = $this->manager->startStream(
            $this->makeJob(),
            VideoSourceInput::disc('/videos/Heat/VIDEO_TS', new DiscTitle(DiscFormat::Dvd, 4)),
            QualityTier::p720(),
            '',
        );

        $command = $this->spawner->lastCommand ?? [];
        self::assertSame(['4', '4'], self::optionValues($command, '-title'));
        self::assertSame(['/videos/Heat/VIDEO_TS', '/videos/Heat/VIDEO_TS'], self::optionValues($command, '-i'));
        self::assertSame(
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/videos/Heat/VIDEO_TS', '--write', $outputDir, '--'],
            array_slice($command, 0, 7),
        );
        self::assertSame(rtrim($outputDir, '/') . '/manifest.mpd', array_last($command));
    }

    public function testALibraryFileEncodeRunsUnwrapped(): void
    {
        $this->manager->startStream($this->makeJob(), VideoSourceInput::file('/videos/source.mkv'), QualityTier::p720(), '');

        self::assertNotContains(NativeMediaCommand::CONFINEMENT_LAUNCHER, $this->spawner->lastCommand ?? []);
    }

    public function testADvdTitleIsNeverStreamCopied(): void
    {
        try {
            $this->manager->startStream(
                $this->makeJob(),
                VideoSourceInput::disc('/videos/Heat/VIDEO_TS', new DiscTitle(DiscFormat::Dvd, 1)),
                'copy',
                '',
                presentationSelection: new PresentationSelection('copy', str_repeat('d', 32), 0, 1, 'mp4'),
            );
            self::fail('A DVD title started a stream copy.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(0, $this->spawner->spawnCount);
    }

    public function testABlurayCopyRunsConfinedWithItsAudioConverted(): void
    {
        $outputDir = $this->manager->startStream(
            $this->makeJob(),
            VideoSourceInput::disc('/videos/Heat', new DiscTitle(DiscFormat::Bluray, 800)),
            'copy',
            '',
            presentationSelection: new PresentationSelection('copy', str_repeat('d', 32), 0, 1, 'mp4'),
            sourceBoundary: 600.0,
            copyVideoCodec: 'hevc',
            copyAudioConversion: new CopyAudioConversion(AudioProfile::streamingStereo(), AacImplementation::FdkAac, ''),
        );

        $command = $this->spawner->lastCommand ?? [];
        self::assertSame(
            [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', '/videos/Heat', '--write', $outputDir, '--'],
            array_slice($command, 0, 7),
        );
        self::assertSame(['bluray:/videos/Heat'], self::optionValues($command, '-i'));
        self::assertSame([['hvc1'], ['libfdk_aac'], ['atrim=start=600.000000,aresample=48000:first_pts=28800000']], [
            self::optionValues($command, '-tag:v'), self::optionValues($command, '-c:a'), self::optionValues($command, '-af'),
        ]);
    }

    public function testStartStreamIdempotentReturnsExistingDir(): void
    {
        $job = $this->makeJob();

        $dir1 = $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        $dir2 = $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');

        self::assertSame($dir1, $dir2);
        self::assertSame(1, $this->spawner->spawnCount, 'Should not re-spawn for same job');
    }

    public function testStopStreamKillsProcessAndClearsState(): void
    {
        $job = $this->makeJob();

        $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        self::assertTrue($this->manager->isStreaming($job->getId()));

        $this->manager->stopStream($job->getId());
        self::assertFalse($this->manager->isStreaming($job->getId()));
        self::assertNotEmpty($this->spawner->signals, 'Should have sent a kill signal');
    }

    public function testStopStreamNoOpIfNotRunning(): void
    {
        $jobId = Uuid::v4();

        // Should not throw
        $this->manager->stopStream($jobId);
        self::assertFalse($this->manager->isStreaming($jobId));
    }

    public function testPauseStreamSendsSigstop(): void
    {
        $job = $this->makeJob();
        $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');

        $this->spawner->running = true;
        $this->manager->pauseStream($job->getId());

        self::assertContains('pause', $this->spawner->signals, 'Should send SIGSTOP (19)');
    }

    public function testResumeStreamSendsSigcont(): void
    {
        $job = $this->makeJob();
        $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');

        $this->manager->resumeStream($job->getId());

        self::assertContains('resume', $this->spawner->signals, 'Should send SIGCONT (18)');
    }

    public function testPauseNoOpIfNotRunning(): void
    {
        $this->manager->pauseStream(Uuid::v4());
        self::assertEmpty($this->spawner->signals);
    }

    public function testEnforceConcurrencyRejectsAtCapacity(): void
    {
        $jobs = [];
        for ($i = 0; $i < 3; $i++) {
            $jobs[$i] = $this->makeJob();
            $this->manager->startStream($jobs[$i], VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        }

        self::assertSame(3, $this->manager->getActiveStreamCount());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Maximum concurrent streams');

        $jobs[3] = $this->makeJob();
        $this->manager->startStream($jobs[3], VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
    }

    public function testStopAllKillsAllStreams(): void
    {
        $jobs = [];
        for ($i = 0; $i < 2; $i++) {
            $jobs[$i] = $this->makeJob();
            $this->manager->startStream($jobs[$i], VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        }

        $this->manager->stopAll();

        self::assertSame(0, $this->manager->getActiveStreamCount());
        foreach ($jobs as $job) {
            self::assertFalse($this->manager->isStreaming($job->getId()));
        }
    }

    public function testPollOnceReturnsFalseForUnknownJob(): void
    {
        self::assertFalse($this->manager->pollOnce(Uuid::v4()));
    }

    public function testPollOnceReturnsRunningStateFromSpawner(): void
    {
        $job = $this->makeJob();
        $outputDir = $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        // Produce a segment so the exit is treated as normal completion.
        PublishedPresentationFixture::write($outputDir);

        $this->spawner->running = true;
        self::assertTrue($this->manager->pollOnce($job->getId()));

        $this->spawner->running = false;
        self::assertFalse($this->manager->pollOnce($job->getId()));
    }

    public function testEncoderWorkAddsEachAttemptsCpuAndPublishedVideo(): void
    {
        $job = $this->makeJob();
        $first = $this->scannerDirectory();
        $second = $this->scannerDirectory();
        try {
            $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', outputDirectory: $first);
            PublishedPresentationFixture::write($first, count: 2, complete: false);
            $this->spawner->cpuSeconds = 9.0;
            self::assertTrue($this->manager->pollOnce($job->getId()));
            self::assertEquals(new EncoderWork(9.0, 12.0), $this->manager->encoderWork($job->getId()));

            // The terminal receipt covers CPU spent after the last poll.
            $this->spawner->closeCpuSeconds = 15.0;
            $this->manager->stopStream($job->getId());
            self::assertEquals(new EncoderWork(15.0, 12.0), $this->manager->encoderWork($job->getId()));

            // A seek restarts the encoder; its work adds to the stopped attempt's.
            $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', outputDirectory: $second);
            PublishedPresentationFixture::write($second, count: 1, complete: false);
            $this->spawner->cpuSeconds = 4.0;
            self::assertTrue($this->manager->pollOnce($job->getId()));
            self::assertEquals(new EncoderWork(19.0, 18.0), $this->manager->encoderWork($job->getId()));

            $this->spawner->closeCpuSeconds = 5.0;
            $this->manager->stopStream($job->getId());
            self::assertEquals(new EncoderWork(20.0, 18.0), $this->manager->takeEncoderWork($job->getId()));
            self::assertEquals(new EncoderWork(0.0, 0.0), $this->manager->encoderWork($job->getId()));
        } finally {
            $this->removeScannerDirectory($first);
            $this->removeScannerDirectory($second);
        }
    }

    public function testPollOnceThrowsWhenProcessExitsWithoutOutput(): void
    {
        $job = $this->makeJob();
        $this->manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');

        $this->spawner->running = true;
        self::assertTrue($this->manager->pollOnce($job->getId()));

        // Simulate FFmpeg dying instantly with an error on stderr.
        $this->spawner->running = false;
        $this->spawner->exitCode = 1;

        try {
            $this->manager->pollOnce($job->getId());
            self::fail('Expected FFmpegProcessFailedException');
        } catch (FFmpegProcessFailedException $e) {
            self::assertSame(1, $e->getExitCode());
        }
    }

    public function testPollOnceMarksNewSegmentsAvailable(): void
    {
        $availability = $this->createMock(SegmentAvailabilityInterface::class);
        $this->availability = $availability;
        $this->manager = $this->createTranscodeStreamManagerFixture();

        $job = $this->makeJob();
        $outputDir = sys_get_temp_dir() . '/stream-avail-test-' . uniqid('', true);
        @mkdir($outputDir, 0755, true);

        // Native numbering starts at six, but the public ordinal starts at zero.
        $segPath = $outputDir . '/track-0-seg-00006.m4s';
        PublishedPresentationFixture::write($outputDir, startNumber: 6);

        // Override storage to return our dir
        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('resolveJobDirectory')->willReturn($outputDir);

        $manager = new TranscodeStreamManager(
            availability: $this->availability,
            storage: $storage,
            segmentEncoder: $this->segmentEncoder,
            logger: new NullLogger(),
            spawner: $this->spawner,
        );

        $this->spawner->running = true;
        $manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');

        $availability
            ->expects(self::once())
            ->method('markReady')
            ->with($job->getId(), '720p/video', 0, $segPath);

        $manager->pollOnce($job->getId());

        // Clean up
        $this->removeScannerDirectory($outputDir);
    }

    public function testPollOnceDoesNotRemarkAlreadyMarkedSegments(): void
    {
        $availability = $this->createMock(SegmentAvailabilityInterface::class);
        $this->availability = $availability;
        $this->manager = $this->createTranscodeStreamManagerFixture();

        $job = $this->makeJob();
        $outputDir = sys_get_temp_dir() . '/stream-remark-test-' . uniqid('', true);
        @mkdir($outputDir, 0755, true);

        PublishedPresentationFixture::write($outputDir);

        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('resolveJobDirectory')->willReturn($outputDir);

        $manager = new TranscodeStreamManager(
            availability: $this->availability,
            storage: $storage,
            segmentEncoder: $this->segmentEncoder,
            logger: new NullLogger(),
            spawner: $this->spawner,
        );

        $this->spawner->running = true;
        $manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');

        $availability->expects(self::once())->method('markReady');

        // Poll twice — markReady should only fire once
        $manager->pollOnce($job->getId());
        $manager->pollOnce($job->getId());

        $this->removeScannerDirectory($outputDir);
    }

    public function testScannerPublishesOnlyFilesReferencedByNativeIndex(): void
    {
        $directory = $this->scannerDirectory();
        try {
            PublishedPresentationFixture::write($directory);
            file_put_contents($directory . '/track-0-seg-00002.m4s', PublishedPresentationFixture::fragment());
            foreach (['v1_a0_720p_1', 'v0_a1_720p_2', 'v0_a0_1080p_3', 'junk_4', 'v0_a0_720p_5_extra', 'v0_a0_720p_' . str_repeat('9', 100)] as $name) {
                file_put_contents($directory . '/' . $name . '.m4s', 'not-this-rendition');
            }
            mkdir($directory . '/v0_a0_720p_6.m4s');
            $availability = $this->createMock(SegmentAvailabilityInterface::class);
            $availability->expects(self::once())->method('markReady')
                ->with(self::anything(), '720p/video', 0, $directory . '/track-0-seg-00001.m4s');
            [$manager, $job] = $this->scannerManager($directory, $availability);
            self::assertTrue($manager->pollOnce($job->getId()));
        } finally { $this->removeScannerDirectory($directory); }
    }

    public function testTemporarySegmentIsInvisibleUntilPublishedRename(): void
    {
        $directory = $this->scannerDirectory();
        try {
            $published = $directory . '/track-0-seg-00006.m4s';
            $temporary = $published . '.tmp';
            PublishedPresentationFixture::write($directory, startNumber: 6);
            rename($published, $temporary);
            $observed = [];
            $availability = $this->createStub(SegmentAvailabilityInterface::class);
            $availability->method('markReady')->willReturnCallback(static function (Uuid $jobId, string $tier, int $index, string $path) use (&$observed): void {
                $observed[] = [$tier, $index, $path];
            });
            [$manager, $job] = $this->scannerManager($directory, $availability);
            $manager->pollOnce($job->getId());
            self::assertSame([], $observed);
            self::assertTrue(rename($temporary, $published));
            $manager->pollOnce($job->getId());
            $manager->pollOnce($job->getId());
            self::assertSame([['720p/video', 0, $published]], $observed);
        } finally { $this->removeScannerDirectory($directory); }
    }

    public function testPublicationReplacesCachedEmptyFileAndBecomesReady(): void
    {
        $directory = $this->scannerDirectory();
        try {
            $published = $directory . '/track-0-seg-00001.m4s';
            PublishedPresentationFixture::write($directory);
            $temporary = $published . '.tmp';
            file_put_contents($published, '');
            file_put_contents($temporary, PublishedPresentationFixture::fragment());
            self::assertSame(0, filesize($published));
            $availability = $this->createMock(SegmentAvailabilityInterface::class);
            $availability->expects(self::once())->method('markReady')->with(self::anything(), '720p/video', 0, $published);
            [$manager, $job] = $this->scannerManager($directory, $availability);
            $manager->pollOnce($job->getId());
            // A separate producer does not invalidate this process's stat cache.
            $process = proc_open([PHP_BINARY, '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);', $temporary, $published], [], $pipes);
            self::assertIsResource($process);
            self::assertSame(0, proc_close($process));
            $manager->pollOnce($job->getId());
        } finally { $this->removeScannerDirectory($directory); }
    }

    public function testUnrelatedFinalDoesNotMaskExitedProcessWithNoOutput(): void
    {
        $directory = $this->scannerDirectory();
        try {
            file_put_contents($directory . '/v0_a0_1080p_0.m4s', 'other-tier');
            $availability = $this->createMock(SegmentAvailabilityInterface::class);
            $availability->expects(self::never())->method('markReady');
            [$manager, $job] = $this->scannerManager($directory, $availability);
            $this->spawner->running = false;
            $this->spawner->exitCode = 1;
            $this->expectException(FFmpegProcessFailedException::class);
            $manager->pollOnce($job->getId());
        } finally { $this->removeScannerDirectory($directory); }
    }

    public function testSuccessfulExitWithOnlyInitDoesNotComplete(): void
    {
        $directory = $this->scannerDirectory();
        try {
            file_put_contents($directory . '/init.mp4', 'init');
            [$manager, $job] = $this->scannerManager($directory, $this->createStub(SegmentAvailabilityInterface::class));
            $this->spawner->running = false;
            $this->spawner->exitCode = 0;
            $this->expectException(FFmpegProcessFailedException::class);
            $manager->pollOnce($job->getId());
        } finally { $this->removeScannerDirectory($directory); }
    }

    #[DataProvider('failedExitCodes')]
    public function testConfirmedFailedProcessThrowsEvenWithCompletedOutput(int $exitCode): void
    {
        $directory = $this->scannerDirectory();
        try {
            PublishedPresentationFixture::write($directory);
            [$manager, $job] = $this->scannerManager($directory, $this->createStub(SegmentAvailabilityInterface::class));
            $this->spawner->running = false;
            $this->spawner->exitCode = $exitCode;
            try {
                $manager->pollOnce($job->getId());
                self::fail('Completed fragments must not hide a confirmed encoder failure.');
            } catch (FFmpegProcessFailedException $error) {
                self::assertSame($exitCode, $error->getExitCode());
            }
        } finally { $this->removeScannerDirectory($directory); }
    }

    public function testTrackAvailabilityUsesGenerationAndIndependentPublicOrdinals(): void
    {
        $directory = $this->scannerDirectory();
        try {
            PublishedPresentationFixture::write($directory, audio: true, startNumber: 8);
            $observed = [];
            $availability = $this->createStub(SegmentAvailabilityInterface::class);
            $availability->method('markReady')->willReturnCallback(static function (Uuid $jobId, string $tier, int $index, string $path) use (&$observed): void {
                $observed[] = [$tier, $index, basename($path)];
            });
            $storage = $this->createStub(TranscodeStoragePortInterface::class);
            $storage->method('resolveJobDirectory')->willReturn($directory);
            $manager = new TranscodeStreamManager($availability, $storage, $this->segmentEncoder, new NullLogger(), $this->spawner);
            $job = $this->makeJob();
            $manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '', generation: 4);
            $manager->pollOnce($job->getId());
            $manager->pollOnce($job->getId());
            self::assertSame([
                ['720p/generation-4/video', 0, 'track-0-seg-00008.m4s'],
                ['720p/generation-4/audio', 0, 'track-1-seg-00008.m4s'],
            ], $observed);
        } finally { $this->removeScannerDirectory($directory); }
    }

    public function testSuccessfulExitRequiresFinalNativeManifest(): void
    {
        $directory = $this->scannerDirectory();
        try {
            PublishedPresentationFixture::write($directory, complete: false);
            [$manager, $job] = $this->scannerManager($directory, $this->createStub(SegmentAvailabilityInterface::class));
            $this->spawner->running = false;
            $this->expectException(FFmpegProcessFailedException::class);
            $manager->pollOnce($job->getId());
        } finally { $this->removeScannerDirectory($directory); }
    }

    /** @return iterable<string,array{int}> */
    public static function failedExitCodes(): iterable
    {
        yield 'confirmed nonzero exit' => [1];
        yield 'unavailable exit code' => [-1];
    }

    private function scannerDirectory(): string
    {
        $directory = sys_get_temp_dir() . '/baander-scanner-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        return $directory;
    }

    /** @return array{TranscodeStreamManager,TranscodeJob} */
    private function scannerManager(string $directory, SegmentAvailabilityInterface $availability): array
    {
        $storage = $this->createStub(TranscodeStoragePortInterface::class);
        $storage->method('resolveJobDirectory')->willReturn($directory);
        $manager = new TranscodeStreamManager($availability, $storage, $this->segmentEncoder, new NullLogger(), $this->spawner);
        $job = $this->makeJob();
        $manager->startStream($job, VideoSourceInput::file('/src.mkv'), QualityTier::p720(), '');
        return [$manager, $job];
    }

    private function removeScannerDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($directory);
    }

    private function makeJob(): TranscodeJob
    {
        return TranscodeJob::create(videoId: Uuid::v4(), qualityTier: QualityTier::p720(), outputDirectory: '/tmp/test-job', ownerUserId: Uuid::generate());
    }

    /**
     * @param list<string> $command
     * @return list<string> the value after each occurrence of the option
     */
    private static function optionValues(array $command, string $option): array
    {
        return array_map(static fn(int $index): string => $command[$index + 1], array_keys($command, $option, true));
    }
}

/**
 * Stub process spawner that records calls without spawning real processes.
 */
final class StubSpawner implements ProcessSpawnerInterface
{
    public int $spawnCount = 0;
    public mixed $lastHandle = null;
    public bool $running = true;
    public int $exitCode = 0;
    public float $cpuSeconds = 0.0;
    public float $closeCpuSeconds = 0.0;
    /** @var list<string> */
    public array $signals = [];

    /** @var list<string>|null */
    public ?array $lastCommand = null;

    public function spawn(array $command): mixed
    {
        $this->spawnCount++;
        $this->lastCommand = $command;
        return $this->lastHandle = 'attempt-' . $this->spawnCount;
    }

    public function status(mixed $handle): array
    {
        return ['state' => $this->running ? 'running' : 'exited', 'stdout' => '', 'stderr' => '', 'exitCode' => $this->exitCode, 'error' => null, 'cpuSeconds' => $this->cpuSeconds];
    }

    public function signal(mixed $handle, string $signal): void
    {
        $this->signals[] = $signal;
    }

    public function close(mixed $handle): float
    {
        return $this->closeCpuSeconds;
    }
}

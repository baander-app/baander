<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Swoole;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Application\Service\DiscTitleAvailability;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Application\Port\VideoAvailabilityPortInterface;
use App\Catalog\Domain\ReadModel\VideoPlacementPath;
use App\Catalog\Domain\Repository\DiscTitleBindingRepositoryInterface;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Catalog\Infrastructure\VideoService;
use App\Library\Application\Port\LibraryDiscBackupsInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Library\Infrastructure\Filesystem\LibraryMediaFileResolver;
use App\QoL\Application\Port\StreamAdmissionPortInterface;
use App\QoL\Domain\ValueObject\EncoderWork;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Tests\Support\PublishedPresentationFixture;
use App\Tests\Support\StubAacImplementationProbe;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\TranscodeExecutionClaim;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\SubtitleAssetPreparationPort;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\Model\TranscodeJob;
use App\Transcode\Domain\Model\TranscodeJobState;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\TranscodeStatus;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\EncodePresentationIdentity;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetPreparation;
use App\Transcode\Infrastructure\Subtitle\SubtitleAssetWorker;
use Symfony\Component\Process\Process;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Swoole\LoopLockRenewalTimerInterface;
use App\Transcode\Infrastructure\Swoole\ProcessSpawnerInterface;
use App\Transcode\Infrastructure\Swoole\SourceFileDigest;
use App\Transcode\Infrastructure\Swoole\TranscodeProcessPool;
use App\Transcode\Domain\ValueObject\SessionState;
use App\Transcode\Infrastructure\Swoole\TranscodeSessionSubscriber;
use App\Transcode\Infrastructure\Swoole\TranscodeStreamManager;
use App\Transcode\Infrastructure\Swoole\TranscodeStreamReplaced;
use App\Transcode\Infrastructure\Transcode\SubtitleBurnInResolver;
use Closure;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class TranscodeWorkerExecutionTest extends TestCase
{
    private string $root;
    private TranscodeJob $job;
    private Video $video;
    private TranscodeSession $session;
    private ?TranscodeExecutionClaim $current;
    private TranscodeSessionSubscriber $worker;
    private Closure $workerForPolicy;
    private VideoExecutionSpawner $spawner;
    /** @var list<string> */
    private array $observed = [];
    /** @var list<?string> */
    private array $observedErrors = [];
    private int $allocations = 0;
    /** @var list<array{float, float}> encoder CPU and output seconds reported while running */
    private array $observedWork = [];
    /** @var array{float, float}|null encoder CPU and output seconds reported at completion */
    private ?array $completedWork = null;
    /** Whether the encoder admission and completion named was hardware; null until reported. */
    private ?bool $admittedHardware = null;
    private ?bool $completedHardware = null;
    /** The source height admission and completion named; null until reported. */
    private ?int $admittedSourceHeight = null;
    private ?int $completedSourceHeight = null;
    /** The target bitrate admission and completion named; null until reported. */
    private ?int $admittedBitrate = null;
    private ?int $completedBitrate = null;
    /** The encoder the worker resolves; replaced before a worker runs. */
    private SegmentEncoder $segmentEncoder;
    private int $releases = 0;
    private int $savesAfterLoss = 0;
    private ?Closure $onDispatch = null;
    private VideoExecutionRenewalTimer $timer;
    private bool $renewAllowed = true;
    private ?Closure $onFence = null;
    private ?Closure $onRefresh = null;
    private float $sourceDuration = 6.0;
    /** @var array<string, mixed>|null */
    private ?array $sourceProbeOutput = null;
    /** @var list<array{pts_time: string}> */
    private array $localVideoPackets = [];
    private bool $localVideoProbeTimesOut = false;
    private string $sourceFrameRate = '0/0';
    /** @var list<array<string, mixed>>|null */
    private ?array $sourceAudioStreams = null;
    private ?float $sourceTimestampOrigin = null;
    /** @var list<list<string>> */
    private array $probeCommands = [];
    private bool $sourceHasAudio = true;
    private bool $keyframeListingOverflows = false;
    private bool $forbidEncoder = false;
    /** @var list<array<string, mixed>> */
    private array $subtitleStreams = [];
    /** @var array<int, list<string>> */
    private array $subtitleCommands = [];
    /** @var list<int> */
    private array $subtitleStopped = [];
    /** @var list<list<string>> the source probes and listings stopped before their result was read */
    private array $probesStopped = [];
    private int $subtitlePolls = 0;
    private int $subtitleDelay = 0;
    private bool $subtitleFails = false;
    private TranscodeProcessPool $helpers;
    /** What the worker logged. */
    private TestHandler $logs;
    /** How the worker reads a copy source; replaced before a worker is made. */
    private SourceFileDigest $sourceDigest;
    /** @var (Closure(VideoSourceMetadata): VideoSourceMetadata)|null replaces the resolved source, such as with a disc title */
    private ?Closure $sourceOverride = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-worker-video-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->root, 0700);
        file_put_contents($this->root . '/source', 'source');
        $this->video = Video::create($this->root . '/source', hash_file('xxh3', $this->root . '/source'), height: 720, width: 1280);
        $video = $this->video;
        $this->job = TranscodeJob::create($video->getId(), QualityTier::p720(), $this->root, Uuid::generate());
        $this->session = TranscodeSession::create(Uuid::generate(), $this->job->getId(), $video->getId(), AudioProfile::streamingStereo());
        $this->current = $this->claim(1, 1);
        $jobs = $this->createStub(TranscodeJobPortInterface::class);
        $jobs->method('findByUuid')->willReturnCallback(fn() => TranscodeJob::reconstitute(clone $this->job->getState()));
        $jobs->method('save')->willReturnCallback(function (TranscodeJob $job): void {
            $this->job = $job;
            if ($this->current === null) {
                ++$this->savesAfterLoss;
            }
        });
        $sessions = $this->createStub(TranscodeSessionPortInterface::class);
        $sessions->method('findByUuid')->willReturnCallback(fn() => $this->session);
        // The worker resolves its source as playback does: inside the library that holds the video.
        $rows = $this->createStub(VideoRepositoryInterface::class);
        $rows->method('findByUuid')->willReturn($video);
        $rows->method('findByPublicId')->willReturn($video);
        $libraryId = Uuid::generate();
        $rows->method('isVisibleByPublicId')->willReturn(true);
        $libraries = $this->createStub(LibraryRepositoryInterface::class);
        $libraries->method('findByUuid')->willReturn(Library::create(
            'Worker films',
            new LibrarySlug('worker-films'),
            new LibraryPath($this->root),
            LibraryType::Movie,
            FilesystemType::Local,
        ));
        $availability = $this->createStub(VideoAvailabilityPortInterface::class);
        $availability->method('availablePaths')->willReturn([
            $video->getId()->toString() => [new VideoPlacementPath($video->getId(), $libraryId, $video->getPath(), $video->getHash())],
        ]);
        $discBackups = $this->createStub(LibraryDiscBackupsInterface::class);
        $videos = new DiscSourceVideoPort(
            new VideoService(
                $rows,
                new LibraryMediaFileResolver($libraries),
                $availability,
                new DiscTitleAvailability($this->createStub(DiscTitleBindingRepositoryInterface::class), $discBackups),
                $discBackups,
            ),
            fn(): ?Closure => $this->sourceOverride,
        );
        $pool = $this->createStub(NativeExecutionClientInterface::class);
        $pool->method('handshake')->willReturn(['ready' => true]);
        $pool->method('signal')->willReturnCallback(function (NativeExecutionHandle $handle): array {
            if ($handle->token === str_repeat('a', 64)) {
                $this->probesStopped[] = $this->probeCommands[$handle->attempt - 1];
            } else {
                $this->subtitleStopped[] = $handle->attempt;
            }
            return ['state' => 'exited'];
        });
        $pool->method('release')->willReturn(true);
        $pool->method('submit')->willReturnCallback(function (array $arguments): NativeExecutionHandle {
            if (self::confinedProgram($arguments) === '/usr/bin/ffprobe' || in_array('framecrc', $arguments, true)) {
                $this->probeCommands[] = $arguments;
                $attempt = count($this->probeCommands);
                ($this->onDispatch)?->__invoke();
                return new NativeExecutionHandle(str_repeat('a', 64), $attempt);
            }
            $index = count($this->subtitleCommands) + 1;
            $this->subtitleCommands[$index] = $arguments;
            return new NativeExecutionHandle(str_repeat('c', 64), $index);
        });
        $pool->method('inspect')->willReturnCallback(function (NativeExecutionHandle $handle): array {
            if ($handle->token === str_repeat('c', 64)) {
                ++$this->subtitlePolls;
                if (in_array($handle->attempt, $this->subtitleStopped, true)) {
                    return ['state' => 'exited', 'exitCode' => 1, 'stderr' => 'Stopped', 'error' => null, 'stdout' => '', 'cpuSeconds' => 0.0];
                }
                if ($this->subtitlePolls <= $this->subtitleDelay) {
                    return ['state' => 'running', 'stdout' => '', 'stderr' => '', 'exitCode' => null, 'error' => null, 'cpuSeconds' => 0.0];
                }
                $arguments = $this->subtitleCommands[$handle->attempt];
                file_put_contents(array_last($arguments), "WEBVTT\n\n00:01.000 --> 00:02.000\nCue\n");
                return ['state' => 'exited', 'exitCode' => $this->subtitleFails ? 1 : 0, 'stderr' => $this->subtitleFails ? 'Failed subtitle conversion' : '', 'error' => null, 'stdout' => '', 'cpuSeconds' => 0.0];
            }
            $probe = $this->probeCommands[$handle->attempt - 1];
            if (in_array('framecrc', $probe, true)) {
                return $this->keyframeListing();
            }
            if (in_array('packet=pts_time', $probe, true)) {
                return ['state' => 'exited', 'exitCode' => $this->localVideoProbeTimesOut ? 1 : 0,
                    'stderr' => $this->localVideoProbeTimesOut ? 'Process timed out' : '', 'error' => null,
                    'cpuSeconds' => 0.0, 'stdout' => json_encode(['packets' => $this->localVideoPackets], JSON_THROW_ON_ERROR)];
            }
            return ['state' => 'exited', 'exitCode' => 0, 'stderr' => '', 'error' => null, 'cpuSeconds' => 0.0, 'stdout' => json_encode($this->sourceProbeOutput ?? [
                'format' => ['duration' => $this->sourceDuration + ($this->sourceTimestampOrigin ?? 0.0),
                    'format_name' => 'matroska,webm', 'start_time' => ($this->sourceTimestampOrigin ?? 0.0) + 8.0],
                'packets' => $this->sourceTimestampOrigin === null ? [] : [['stream_index' => 0, 'pts_time' => $this->sourceTimestampOrigin, 'flags' => 'K_']],
                'streams' => array_merge(
                    [['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1280, 'height' => 720, 'r_frame_rate' => $this->sourceFrameRate, 'has_b_frames' => 0]],
                    $this->sourceHasAudio ? ($this->sourceAudioStreams ?? [['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000']]) : [],
                    $this->subtitleStreams,
                ),
            ], JSON_THROW_ON_ERROR)];
        });
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('refresh')->willReturnCallback(function (): ?TranscodeExecutionClaim {
            $this->onRefresh?->__invoke();

            return $this->current;
        });
        $ownership->method('withOwnership')->willReturnCallback(function (TranscodeExecutionClaim $claim, callable $operation): bool {
            ($this->onFence)?->__invoke();
            if (!$this->claimMatches($claim)) {
                return false;
            }
            $operation();
            return true;
        });
        $ownership->method('observe')->willReturnCallback(function (TranscodeExecutionClaim $claim, string $outcome, ?string $outputDirectory = null, ?string $error = null): bool {
            if (!$this->claimMatches($claim)) {
                return false;
            }
            $this->observed[] = $outcome;
            $this->observedErrors[] = $error;
            return true;
        });
        $ownership->method('release')->willReturnCallback(function (TranscodeExecutionClaim $claim): bool {
            if ($this->claimMatches($claim)) {
                ++$this->releases;
                return true;
            }
            return false;
        });
        $control = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $control->method('renew')->willReturnCallback(fn(): bool => $this->renewAllowed);
        $this->timer = new VideoExecutionRenewalTimer();
        $admission = $this->createStub(StreamAdmissionPortInterface::class);
        $admission->method('admit')->willReturnCallback(function (Uuid $jobId, string $tier, int $bitrate, int $height, bool $hardware): void {
            ++$this->allocations;
            $this->admittedHardware = $hardware;
            $this->admittedSourceHeight = $height;
            $this->admittedBitrate = $bitrate;
        });
        $admission->method('observe')->willReturnCallback(function (Uuid $jobId, EncoderWork $work): void {
            $this->observedWork[] = [$work->cpuSeconds, $work->outputSeconds];
        });
        $admission->method('complete')->willReturnCallback(function (Uuid $jobId, string $tier, int $bitrate, int $height, string $codec, bool $hardware, EncoderWork $work): void {
            --$this->allocations;
            $this->completedWork = [$work->cpuSeconds, $work->outputSeconds];
            $this->completedHardware = $hardware;
            $this->completedSourceHeight = $height;
            $this->completedBitrate = $bitrate;
        });
        $storage = new TranscodeFileStorage(new SegmentFileResolver($this->root));
        $this->segmentEncoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software('libx264'));
        $lazyEncoder = fn(): SegmentEncoder => $this->forbidEncoder ? throw new \RuntimeException('Copy resolved an encoder') : $this->segmentEncoder;
        $this->spawner = new VideoExecutionSpawner();
        $streams = new TranscodeStreamManager($storage, $lazyEncoder, new NullLogger(), $this->spawner);
        $this->helpers = new TranscodeProcessPool($pool, new NullLogger(), new JsonEncoder(), new DeploymentProfile());
        $this->logs = new TestHandler();
        $logger = new Logger('worker', [$this->logs]);
        $this->sourceDigest = new SourceFileDigest();
        $this->workerForPolicy = fn(MediaExecutionPolicy $policy, ?AacImplementationProbe $probe = null, ?SubtitleBurnInResolver $subtitles = null): TranscodeSessionSubscriber => new TranscodeSessionSubscriber($policy, $jobs, $sessions, $storage, $this->helpers, $lazyEncoder, $videos, $logger, $ownership, $control, $streams, $probe ?? new StubAacImplementationProbe(), $this->timer, $admission, subtitleBurnIn: $subtitles, sourceDigest: $this->sourceDigest);
        $this->worker = ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()));
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
        new Filesystem()->remove($this->root . '-outside');
    }

    public function testAMissingSelectedAacImplementationFailsTheJobBeforeTheEncoderStarts(): void
    {
        $this->current = $this->claim(1, 1, implementation: AacImplementation::Bac);
        $probe = new StubAacImplementationProbe(['libfdk_aac', 'aac'], ['libfdk_aac', 'aac']);
        $worker = ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()), $probe);
        $worker->run($this->current, static fn(): bool => false);
        self::assertContains('failed', $this->observed);
        self::assertSame([], $this->spawner->commands, 'no encoder was spawned');
        self::assertSame('AAC implementation "Bånder Audio Core" is not available in this FFmpeg build', $this->job->getFailReason());
    }

    public function testAnAvailableSelectedAacImplementationReachesTheEncoderCommand(): void
    {
        $this->current = $this->claim(1, 1, implementation: AacImplementation::FdkAac);
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertNotContains('failed', $this->observed);
        self::assertNotSame([], $this->spawner->commands);
        self::assertSame('libfdk_aac', $this->spawner->commands[0][array_search('-c:a', $this->spawner->commands[0], true) + 1]);
    }

    public function testACopySessionNeverNeedsTheSelectedAacImplementation(): void
    {
        $this->copyWorker();
        $this->current = $this->claim(1, 1, implementation: AacImplementation::Bac);
        $worker = ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)), $this->probeWithout('libbac'));
        $worker->run($this->current, static fn(): bool => false);
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
    }

    public function testASourceWithoutAudioNeverNeedsTheSelectedAacImplementation(): void
    {
        $this->sourceHasAudio = false;
        $this->current = $this->claim(1, 1, implementation: AacImplementation::Bac);
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()), $this->probeWithout('libbac'))->run($this->current, static fn(): bool => false);
        self::assertNotContains('failed', $this->observed);
        self::assertNotSame([], $this->spawner->commands);
    }

    public function testAnOpusSessionFromAnAacSourceNeedsTheSelectedImplementationAsDecoder(): void
    {
        $this->current = $this->claim(1, 1, profile: AudioProfile::opusStereo(), implementation: AacImplementation::Bac);
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()), $this->probeWithout('libbac'))->run($this->current, static fn(): bool => false);
        self::assertContains('failed', $this->observed);
        self::assertSame([], $this->spawner->commands, 'no encoder was spawned');
        self::assertSame('AAC implementation "Bånder Audio Core" is not available in this FFmpeg build', $this->job->getFailReason());
    }

    public function testAnOpusSessionFromANonAacSourceNeverNeedsTheSelectedImplementation(): void
    {
        $this->sourceAudioStreams = [['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'flac', 'channels' => 2, 'sample_rate' => '48000']];
        $this->current = $this->claim(1, 1, profile: AudioProfile::opusStereo(), implementation: AacImplementation::Bac);
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()), $this->probeWithout('libbac'))->run($this->current, static fn(): bool => false);
        self::assertNotContains('failed', $this->observed);
        self::assertNotSame([], $this->spawner->commands);
        self::assertNotContains('libbac', $this->spawner->commands[0]);
    }

    private function probeWithout(string $codec): StubAacImplementationProbe
    {
        $all = ['libbac', 'libfdk_aac', 'aac'];
        $present = array_diff($all, [$codec]) |> array_values(...);

        return new StubAacImplementationProbe($present, $present);
    }

    public function testRemuxRejectsRecoveredVideoBeforeNativeWorkAndTerminatesTheClaim(): void
    {
        $worker = ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)));
        $worker->run($this->current, static fn(): bool => false);
        self::assertSame(['failed'], $this->observed);
        self::assertSame(['Audio and video encoding is unavailable in a remux deployment.'], $this->observedErrors);
        self::assertSame(1, $this->releases);
        self::assertSame(0, $this->allocations);
        self::assertSame([], $this->probeCommands);
        self::assertSame([], $this->subtitleCommands);
    }

    public function testRemuxCopiesWithoutResolvingEncoderAndPublishesSourceTiming(): void
    {
        $worker = $this->copyWorker();
        $worker->run($this->current, static fn(): bool => false);
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
        self::assertSame(0, $this->allocations);
        self::assertSame(1, $this->releases);
        self::assertContains('copy', $this->spawner->commands[0]);
        self::assertNotContains('-vf', $this->spawner->commands[0]);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('copy', $metadata['videoEncoder']);
        self::assertSame(6, $metadata['duration']);
        self::assertSame(0, $metadata['startTime']);
        self::assertSame('aac', $metadata['audioCodec']);
    }

    public function testACopyJobStatesTheRatesOfItsSourceStreams(): void
    {
        $worker = $this->copyWorker();
        $this->sourceProbeOutput['streams'][0] += ['r_frame_rate' => '50/1', 'bit_rate' => '8000000'];
        $this->sourceProbeOutput['streams'][1]['bit_rate'] = '160000';

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['h264', 8_000_000, 50.0, 'aac', 160_000], $this->describedOutput());
    }

    public function testACopyJobStatesNoRateItsSourceDoesNotState(): void
    {
        $this->copyWorker()->run($this->current, static fn(): bool => false);

        self::assertSame(['h264', 0, 0.0, 'aac', 0], $this->describedOutput());
    }

    /** @return array{?string, int, float, ?string, int} */
    private function describedOutput(): array
    {
        return [
            $this->job->getVideoCodec(),
            $this->job->getVideoBitrate(),
            $this->job->getFramerate(),
            $this->job->getAudioCodec(),
            $this->job->getAudioBitrate(),
        ];
    }

    /**
     * AAC whose first packet comes 0.479 s after the first keyframe would reach MP4 behind an empty edit,
     * which Chromium ignores. The copy converts it, padded with silence from the keyframe, where the
     * deployment can encode audio, and keeps the plain copy, with a warning, where it cannot.
     */
    public function testACopyConvertsAudioThatStartsAfterItsFirstKeyframe(): void
    {
        $this->copyWorker();
        $this->sourceProbeOutput['packets'][] = ['stream_index' => 1, 'pts_time' => '3.729', 'flags' => 'K_'];
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()))->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        $command = $this->spawner->commands[0];
        self::assertSame('aac', $command[array_search('-c:a', $command, true) + 1]);
        self::assertSame('atrim=start=3.250000,aformat=channel_layouts=stereo,aresample=48000:first_pts=156000', $command[array_search('-af', $command, true) + 1]);
        self::assertNotContains('-tag:a', $command);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['aac', 2], [$metadata['audioCodec'], $metadata['audioChannels']]);
    }

    public function testARemuxCopyKeepsLateAudioAndLogsTheDelay(): void
    {
        $worker = $this->copyWorker();
        $this->sourceProbeOutput['packets'][] = ['stream_index' => 1, 'pts_time' => '3.729', 'flags' => 'K_'];
        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        $command = $this->spawner->commands[0];
        self::assertSame('copy', $command[array_search('-c', $command, true) + 1]);
        self::assertNotContains('-af', $command);
        $warnings = array_values(array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => str_contains($record->message, 'cannot pad')));
        self::assertSame([479], array_map(static fn(LogRecord $record): mixed => $record->context['audioDelayMs'] ?? null, $warnings));
    }

    /** Matroska rounds its timestamps to the millisecond, so a delay within one keeps the audio copied. */
    public function testACopyKeepsAudioThatStartsWithinAMillisecondOfItsFirstKeyframe(): void
    {
        $this->copyWorker();
        $this->sourceProbeOutput['packets'][] = ['stream_index' => 1, 'pts_time' => '3.2505', 'flags' => 'K_'];
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()))->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        $command = $this->spawner->commands[0];
        self::assertSame(['copy', 'mp4a'], [$command[array_search('-c', $command, true) + 1], $command[array_search('-tag:a', $command, true) + 1]]);
        self::assertNotContains('-af', $command);
    }

    public function testCopyPauseReplacementAndCancellationRetainOwnedLifecycle(): void
    {
        $worker = $this->copyWorker();
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase++ === 0) {
                $this->current = $this->claim(2, 2, 'paused');
            } elseif (count($this->spawner->commands) === 2) {
                $this->current = $this->claim(2, 3, 'cancelled');
            }
        };
        $worker->run($this->current, static fn(): bool => false);
        self::assertCount(2, $this->spawner->commands);
        self::assertContains('cancelled', $this->observed);
        self::assertNotContains('failed', $this->observed);
        self::assertSame(['spawn:1', 'kill:1', 'close:1', 'spawn:2'], array_slice($this->spawner->events, 0, 4));
        self::assertSame(1, $this->releases);
    }

    public function testCopyRecoveryUsesAFreshGenerationAfterOwnershipLoss(): void
    {
        $worker = $this->copyWorker();
        $this->spawner->running = true;
        $this->spawner->onRunning = function (): void {
            $this->current = null;
        };
        $worker->run($this->current, static fn(): bool => false);
        self::assertNotContains('failed', $this->observed);
        self::assertNotContains('complete', $this->observed);
        $this->current = $this->claim(2, 2);
        $this->spawner->onRunning = null;
        $this->spawner->running = false;
        $worker->run($this->current, static fn(): bool => false);
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
        self::assertStringEndsWith('/generation-2', $this->job->getOutputDirectory());
        self::assertSame(0, $this->allocations);
    }

    public function testACopySourceChangedSinceItsAdmissionFailsBeforeItIsProbedOrCopied(): void
    {
        $worker = $this->copyWorker();
        file_put_contents($this->root . '/source', ' and more', FILE_APPEND);

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame('The admitted source changed before copy execution.', $this->observedErrors[1]);
        $this->assertOnlyTheListingRanAndWasStopped();
        self::assertSame([], $this->spawner->commands);
        self::assertSame(1, $this->releases);
    }

    /** Both read the whole file, so the listing starts before the digest; the probe waits until both are done. */
    public function testACopyListsItsKeyframesWhileItsSourceIsVerifiedAndProbesItAfterwards(): void
    {
        $steps = [];
        $now = 0;
        $this->sourceDigest = new SourceFileDigest(1, static function () use (&$steps, &$now): int {
            $steps[] = 'digest';

            return ++$now;
        });
        $worker = $this->copyWorker();
        $this->onDispatch = function () use (&$steps): void {
            $steps[] = in_array('framecrc', array_last($this->probeCommands) ?? [], true) ? 'listing' : 'probe';
        };

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        $order = array_values(array_filter($steps, static fn(string $step, int $at): bool => $at === 0 || $steps[$at - 1] !== $step, ARRAY_FILTER_USE_BOTH));
        self::assertSame(['listing', 'digest', 'probe'], array_slice($order, 0, 3));
        self::assertCount(1, array_keys($steps, 'listing', true));
        self::assertSame([], $this->probesStopped);
    }

    /**
     * A seek during the source verification moves the claim to a new revision, and the failure is
     * recorded under it after the write fenced on the old one is refused; the claim is released
     * under that revision too.
     */
    public function testAFailureAfterTheClaimMovedOnReleasesTheClaimUnderItsLatestRevision(): void
    {
        $worker = $this->copyWorker();
        file_put_contents($this->root . '/source', ' and more', FILE_APPEND);
        $this->sourceOverride = function (VideoSourceMetadata $file): VideoSourceMetadata {
            $this->current = $this->claim(1, 2, position: 33.0);

            return $file;
        };

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame('The admitted source changed before copy execution.', $this->observedErrors[1]);
        self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
        self::assertSame(1, $this->releases);
    }

    /** An exception without a message, such as a replaced stream, still names what failed. */
    public function testAFailureWithoutAMessageRecordsTheExceptionClassAndWhereItWasThrown(): void
    {
        $line = __LINE__ + 2;
        $this->sourceOverride = static function (): never {
            throw new TranscodeStreamReplaced();
        };

        $this->worker->run($this->current, static fn(): bool => false);

        $reason = sprintf('TranscodeStreamReplaced at %s:%d', basename(__FILE__), $line);
        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame($reason, $this->observedErrors[1]);
        self::assertSame($reason, $this->job->getFailReason());
        self::assertSame(1, $this->releases);
    }

    public function testAStopDuringTheCopySourceVerificationReleasesWithoutFailureAndStopsTheListing(): void
    {
        $worker = $this->copyWorker();
        // The source is resolved right before its verification, whose first check sees the stop.
        $verifying = false;
        $this->sourceOverride = static function (VideoSourceMetadata $file) use (&$verifying): VideoSourceMetadata {
            $verifying = true;

            return $file;
        };

        $worker->run($this->current, static function () use (&$verifying): bool {
            return $verifying;
        });

        self::assertTrue($verifying);
        self::assertSame(['accepted'], $this->observed);
        $this->assertOnlyTheListingRanAndWasStopped();
        self::assertSame([], $this->spawner->commands);
        self::assertSame(1, $this->releases);
    }

    public function testAStopBetweenTheClaimRecordReadsEndsTheCopySourceVerificationAtItsNextCheck(): void
    {
        // One byte per read and a clock that passes the check interval on every reading: the check
        // runs before each read. The first check reads the claim's record; the second one sees the stop.
        $now = 0;
        $this->sourceDigest = new SourceFileDigest(1, static function () use (&$now): int {
            $now += SourceFileDigest::CHECK_NANOSECONDS;

            return $now;
        });
        $worker = $this->copyWorker();
        $verifying = false;
        $this->sourceOverride = static function (VideoSourceMetadata $file) use (&$verifying): VideoSourceMetadata {
            $verifying = true;

            return $file;
        };
        $checks = 0;

        $worker->run($this->current, static function () use (&$verifying, &$checks): bool {
            return $verifying && ++$checks === 2;
        });

        self::assertSame(2, $checks);
        self::assertSame(['accepted'], $this->observed);
        $this->assertOnlyTheListingRanAndWasStopped();
        self::assertSame([], $this->spawner->commands);
        self::assertSame(1, $this->releases);
    }

    /**
     * A player that names its cursor as soon as the start answers seeks while the copy is still
     * starting: during the source verification, the source probe or the keyframe listing. The copy
     * starts at the sought generation from the 24 s keyframe, one GOP before the cursor's own.
     */
    #[DataProvider('copyStartupSteps')]
    public function testASeekDuringTheCopyStartupStartsTheCopyAtTheSoughtGenerationWithoutFailing(string $step): void
    {
        $worker = $this->copyWorker();
        $this->useLongCopySource();
        // The copy's whole output: three 6 s segments from 24 s, past the cursor at 33 s.
        $this->spawner->initialCount = 3;
        $seek = function (): void {
            $this->current = $this->claim(2, 2, position: 33.0);
        };
        if ($step === 'verification') {
            $this->sourceOverride = static function (VideoSourceMetadata $file) use ($seek): VideoSourceMetadata {
                $seek();

                return $file;
            };
        } else {
            $dispatches = 0;
            $this->onDispatch = static function () use (&$dispatches, $seek, $step): void {
                if (++$dispatches === ($step === 'keyframes' ? 1 : 2)) {
                    $seek();
                }
            };
        }

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertCount(1, $this->spawner->commands);
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
        self::assertStringEndsWith('/generation-2', $this->job->getOutputDirectory());
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(24.0, (float) $metadata['startTime']);
        self::assertSame(1, $this->releases);
    }

    /** @return iterable<string, array{string}> */
    public static function copyStartupSteps(): iterable
    {
        yield 'source verification' => ['verification'];
        yield 'keyframe listing' => ['keyframes'];
        yield 'source probe' => ['probe'];
    }

    /**
     * The cursor at 33 s copies from the 24 s keyframe, one GOP before its own, so it lies in the
     * second published segment and its runway ends in the third.
     */
    public function testARunningCopyAtACursorPastZeroIsFirstOfferedWithTheRunwayAfterItsCursor(): void
    {
        $worker = $this->copyWorker();
        $this->useLongCopySource();
        $this->current = $this->claim(1, 1, position: 33.0);
        $this->spawner->running = true;
        $polls = 0;
        $readyAtCursor = null;
        $readyWithRunway = null;
        $this->spawner->onRunning = function () use (&$polls, &$readyAtCursor, &$readyWithRunway): void {
            ++$polls;
            if ($polls === 1) {
                $this->spawner->publish(2);
            } elseif ($polls === 2) {
                $readyAtCursor = in_array('ready', $this->observed, true);
                $this->spawner->publish(3);
            } elseif ($polls === 3) {
                $readyWithRunway = in_array('ready', $this->observed, true);
            } else {
                $this->current = $this->claim(1, 2, 'cancelled', position: 33.0);
            }
        };

        $worker->run($this->current, static fn(): bool => false);

        self::assertFalse($readyAtCursor);
        self::assertTrue($readyWithRunway);
        self::assertSame(['accepted', 'ready', 'cancelled'], $this->observed);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(24.0, (float) $metadata['startTime']);
    }

    public function testACancellationDuringTheCopySourceVerificationEndsItCancelledWithoutFailureAndStopsTheListing(): void
    {
        $worker = $this->copyWorker();
        $this->sourceOverride = function (VideoSourceMetadata $file): VideoSourceMetadata {
            $this->current = $this->claim(1, 2, 'cancelled');

            return $file;
        };

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'cancelled'], $this->observed);
        self::assertNotSame(TranscodeStatus::Failed, $this->job->getStatus());
        $this->assertOnlyTheListingRanAndWasStopped();
        self::assertSame([], $this->spawner->commands);
        self::assertSame(1, $this->releases);
    }

    public function testEachExecutionLogsHowLongItsStartupStepsTookOnceAndNotForItsLaterAttempts(): void
    {
        $worker = $this->copyWorker();
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase++ === 0) {
                $this->current = $this->claim(2, 2, 'paused');
            } elseif (count($this->spawner->commands) === 2) {
                $this->current = $this->claim(2, 3, 'cancelled');
            }
        };

        $worker->run($this->current, static fn(): bool => false);

        self::assertCount(2, $this->spawner->commands);
        $started = array_values(array_filter(
            $this->logs->getRecords(),
            static fn(LogRecord $record): bool => $record->message === 'Video execution started',
        ));
        self::assertCount(1, $started);
        self::assertSame(Level::Info, $started[0]->level);
        self::assertSame('copy', $started[0]->context['mode']);
        foreach (['claimToAcceptedMs', 'verifyMs', 'probeMs', 'keyframeListingMs', 'prepareAndSpawnMs', 'claimToSpawnMs'] as $step) {
            self::assertIsFloat($started[0]->context[$step], $step);
        }
    }

    public function testAnEncodeLogsItsStartupStepsWithoutASourceVerificationOrKeyframeListing(): void
    {
        $this->worker->run($this->current, static fn(): bool => false);

        $started = array_values(array_filter(
            $this->logs->getRecords(),
            static fn(LogRecord $record): bool => $record->message === 'Video execution started',
        ));
        self::assertCount(1, $started);
        self::assertSame(['encode', null, null], [$started[0]->context['mode'], $started[0]->context['verifyMs'], $started[0]->context['keyframeListingMs']]);
        self::assertIsFloat($started[0]->context['claimToSpawnMs']);
    }

    public function testAKeyframeListingOverTheOutputBoundFailsThatCopySessionWithItsReason(): void
    {
        $worker = $this->copyWorker();
        $this->keyframeListingOverflows = true;

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame(
            "The source keyframe listing failed: [h264 @ 0x1] warning\nNative output byte limit exceeded.",
            $this->observedErrors[1],
        );
        self::assertSame([], $this->spawner->commands);
        self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
        self::assertSame(1, $this->releases);
    }

    private function assertOnlyTheListingRanAndWasStopped(): void
    {
        self::assertCount(1, $this->probeCommands);
        self::assertContains('framecrc', $this->probeCommands[0]);
        self::assertSame($this->probeCommands, $this->probesStopped);
    }

    /** @return array<string, mixed> the native status of the framecrc keyframe listing */
    private function keyframeListing(): array
    {
        if ($this->keyframeListingOverflows) {
            return ['state' => 'exited', 'exitCode' => 137, 'stdout' => '', 'stderr' => "[h264 @ 0x1] warning\n",
                'error' => 'Native output byte limit exceeded.', 'cpuSeconds' => 0.0];
        }
        $lines = array_map(
            static function (array $frame): string {
                $ticks = (int) round((float) $frame['best_effort_timestamp_time'] * 1000);

                return sprintf("0, %10d, %10d, %8d, %8d, 0x%08x\n", $ticks, $ticks, 41, 4096, 0);
            },
            $this->sourceProbeOutput['frames'] ?? [],
        );

        return ['state' => 'exited', 'exitCode' => 0, 'stdout' => "#tb 0: 1/1000\n" . implode('', $lines), 'stderr' => '', 'error' => null, 'cpuSeconds' => 0.0];
    }

    private function copyWorker(): TranscodeSessionSubscriber
    {
        $this->forbidEncoder = true;
        $state = get_object_vars($this->job->getState());
        $state['qualityTierName'] = 'copy';
        $state['presentationSelection'] = new PresentationSelection('copy', hash_file('xxh3', $this->root . '/source'), 0, 1, 'mp4');
        $this->job = TranscodeJob::reconstitute(new TranscodeJobState(...$state));
        $this->current = $this->claim(1, 1);
        $this->sourceProbeOutput = [
            'format' => ['format_name' => 'matroska', 'start_time' => '3.229', 'duration' => '9.25'],
            'packets' => [['stream_index' => 0, 'pts_time' => '3.25', 'flags' => 'K_']],
            'frames' => [['best_effort_timestamp_time' => '3.25', 'key_frame' => 1]],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1280, 'height' => 720, 'tags' => ['DURATION' => '00:00:09.250']],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000'],
            ],
        ];
        $this->spawner->publishAudio = true;
        return ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)));
    }

    /** A two-minute copy source with a keyframe every 6 s from 0. */
    private function useLongCopySource(): void
    {
        $this->sourceProbeOutput = [
            'format' => ['format_name' => 'matroska', 'start_time' => '0', 'duration' => '120'],
            'packets' => [['stream_index' => 0, 'pts_time' => '0', 'flags' => 'K_']],
            'frames' => array_map(static fn(int $second): array => ['best_effort_timestamp_time' => (string) $second, 'key_frame' => 1], range(0, 114, 6)),
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1280, 'height' => 720, 'tags' => ['DURATION' => '00:02:00.000']],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000'],
            ],
        ];
    }

    public function testADiscTitleIsProbedAndEncodedThroughItsTitleAndTimedByTheDiscMetadata(): void
    {
        $title = new DiscTitle(DiscFormat::Dvd, 2);
        $folder = $this->useDiscSource($title, 12.0);
        $this->subtitleStreams = [['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle', 'tags' => ['language' => 'eng']]];
        $this->sourceProbeOutput = $this->dvdTitleProbe(6.0);
        $this->selectEncode(str_repeat('e', 32));

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        $clause = ['-format_whitelist', 'dvdvideo,mpeg', '-protocol_whitelist', 'file', '-f', 'dvdvideo', '-title', '2', '-i', $folder];
        self::assertSame($clause, array_slice($this->probeCommands[0], -10));
        $confined = [NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', $folder];
        self::assertSame([...$confined, '--', '/usr/bin/ffprobe'], array_slice($this->probeCommands[0], 0, 6));
        $command = $this->spawner->commands[0];
        self::assertSame([...$confined, '--write', dirname(array_last($command)), '--'], array_slice($command, 0, 7));
        self::assertSame([$folder, $folder], self::optionValues($command, '-i'));
        self::assertSame(['2', '2'], self::optionValues($command, '-title'));
        self::assertSame([], $this->subtitleCommands, 'A bitmap disc subtitle is never extracted and never holds readiness.');
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(12.0, (float) $metadata['duration'], 'The title is timed by the disc metadata, not the runtime probe.');
        self::assertSame(str_repeat('e', 32), $metadata['presentationSelection']['sourceHash']);
        $expected = EncodePresentationIdentity::derive(
            VideoSourceInput::disc('/stored/elsewhere', $title),
            str_repeat('e', 32),
            VideoProbeResult::fromProbeOutput($this->dvdTitleProbe(6.0))->withSelectedAudioStream(1),
            QualityTier::p720(),
            AudioProfile::streamingStereo(),
            [],
            $this->encoder(),
        );
        self::assertSame($expected->encodingFingerprint, $metadata['presentationSelection']['encodingFingerprint']);
    }

    public function testADvdTitleIsNeverStreamCopied(): void
    {
        $worker = $this->copyWorker();
        $this->useDiscSource(new DiscTitle(DiscFormat::Dvd, 1), 9.25);

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame('A DVD title is always encoded, never copied.', $this->observedErrors[1]);
        self::assertSame([], $this->probeCommands);
        self::assertSame([], $this->spawner->commands);
        self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
    }

    /**
     * The title's folder is never read as a file: its identity is its title table's revision. The
     * probe, the keyframe listing and the copy open the playlist under the confinement launcher, the
     * copy starts at the first keyframe on the title's clock, its AC-3 is converted to stereo AAC, and
     * the playlist's stated length times it.
     */
    public function testABlurayTitleIsCopiedFromItsPlaylistWithItsAudioConverted(): void
    {
        $this->copyWorker();
        $folder = $this->useBlurayCopy();
        $worker = ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()));

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed, json_encode($this->observedErrors));
        $started = array_values(array_filter($this->logs->getRecords(), static fn(LogRecord $record): bool => $record->message === 'Video execution started'));
        self::assertSame(['copy', null], [$started[0]->context['mode'], $started[0]->context['verifyMs']]);
        // The last probe reads the published manifest, which is no disc input.
        self::assertCount(3, $this->probeCommands);
        self::assertStringEndsWith('/manifest.mpd', array_last($this->probeCommands[2]));
        foreach ([$this->probeCommands[0], $this->probeCommands[1], ...$this->spawner->commands] as $command) {
            self::assertSame([NativeMediaCommand::CONFINEMENT_LAUNCHER, 'confine', '--read', $folder], array_slice($command, 0, 4));
            self::assertSame(['bluray:' . $folder], self::optionValues($command, '-i'));
            self::assertSame(['1'], self::optionValues($command, '-playlist'));
        }
        self::assertContains('framecrc', $this->probeCommands[1]);
        $copy = $this->spawner->commands[0];
        self::assertSame(['600.000000'], self::optionValues($copy, '-ss'));
        self::assertContains('-noaccurate_seek', $copy);
        self::assertSame([['copy'], ['avc1'], ['aac'], ['2']], [
            self::optionValues($copy, '-c:v'), self::optionValues($copy, '-tag:v'), self::optionValues($copy, '-c:a'), self::optionValues($copy, '-ac'),
        ]);
        self::assertStringStartsWith('atrim=start=600.000000,pan=stereo|', self::optionValues($copy, '-af')[0]);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['copy', 0], [$metadata['videoEncoder'], $metadata['startTime']]);
        self::assertEqualsWithDelta(12.012, $metadata['duration'], 0.000001, 'The playlist, not the bitrate estimate, times the title');
    }

    public function testABlurayCopyConvertsItsAudioWithTheSessionsAacImplementationOnlyWhenTheBuildHasIt(): void
    {
        $this->copyWorker();
        $this->useBlurayCopy();
        $this->current = $this->claim(1, 1, implementation: AacImplementation::FdkAac);
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()))->run($this->current, static fn(): bool => false);
        self::assertSame(['libfdk_aac'], self::optionValues($this->spawner->commands[0], '-c:a'));

        $this->observed = [];
        $this->spawner->commands = [];
        $this->current = $this->claim(2, 2, implementation: AacImplementation::Bac);
        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()), $this->probeWithout('libbac'))->run($this->current, static fn(): bool => false);
        self::assertContains('failed', $this->observed);
        self::assertSame([], $this->spawner->commands, 'no copy was spawned');
        self::assertSame('AAC implementation "Bånder Audio Core" is not available in this FFmpeg build', $this->job->getFailReason());
    }

    /** Converting the audio is encoding, which a remux deployment refuses before the keyframe listing. */
    public function testABlurayCopyOnAServerThatEncodesNoVideoFailsBeforeTheCopyStarts(): void
    {
        $worker = $this->copyWorker();
        $this->useBlurayCopy();

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame('Audio and video encoding is unavailable in a remux deployment.', $this->observedErrors[1]);
        self::assertCount(1, $this->probeCommands);
        self::assertSame([], $this->spawner->commands);
    }

    /**
     * A copy for a destination that passes the title's TrueHD through copies it, under its MP4 sample
     * entry and with the flag the MP4 muxer needs for it, even where it starts after the video, which a
     * converted track would be padded for.
     */
    public function testABlurayTitleCopiedForAPassthroughDestinationKeepsItsTrueHd(): void
    {
        $this->copyWorker();
        $this->useBlurayCopy('truehd', audioStart: '600.479000', audioPassthrough: true);
        $published = null;
        $this->spawner->onSpawn = function () use (&$published): void {
            $published ??= json_decode(file_get_contents(dirname(array_last($this->spawner->commands[0])) . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        };

        ($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()))->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed, json_encode($this->observedErrors));
        $copy = $this->spawner->commands[0];
        self::assertSame([['0:0', '0:1'], ['copy'], ['avc1'], ['mlpa'], ['experimental']], [
            self::optionValues($copy, '-map'), self::optionValues($copy, '-c'), self::optionValues($copy, '-tag:v'),
            self::optionValues($copy, '-tag:a'), self::optionValues($copy, '-strict'),
        ]);
        foreach (['-c:a', '-af', '-noaccurate_seek'] as $option) {
            self::assertNotContains($option, $copy);
        }
        self::assertSame(['truehd', 8], [$published['audioCodec'] ?? null, $published['audioChannels'] ?? null]);
    }

    /**
     * Admits a copy of playlist 1 of a Blu-ray folder, probed as the synthetic HDMV feature: H.264 and
     * 5.1 AC-3 on a clock that starts at 600 s, keyframes about a second apart. Returns the folder.
     */
    private function useBlurayCopy(string $audioCodec = 'ac3', string $audioStart = '600.000000', bool $audioPassthrough = false): string
    {
        $folder = $this->useDiscSource(new DiscTitle(DiscFormat::Bluray, 1), 12.012);
        $state = get_object_vars($this->job->getState());
        $state['presentationSelection'] = new PresentationSelection('copy', str_repeat('e', 32), 0, 1, 'mp4', audioPassthrough: $audioPassthrough);
        $this->job = TranscodeJob::reconstitute(new TranscodeJobState(...$state));
        $this->current = $this->claim(1, 1);
        $this->sourceProbeOutput = [
            'format' => ['format_name' => 'mpegts', 'start_time' => '600.000000', 'duration' => '11.168000'],
            'packets' => [['stream_index' => 1, 'pts_time' => $audioStart, 'flags' => 'K__'], ['stream_index' => 0, 'pts_time' => '600.000000', 'flags' => 'K__']],
            'frames' => array_map(static fn(int $second): array => ['best_effort_timestamp_time' => (string) (600 + $second * 1.001), 'key_frame' => 1], range(0, 11)),
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1920, 'height' => 1080, 'start_time' => '600.000000', 'duration' => '11.136111'],
                $audioCodec === 'ac3'
                    ? ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'ac3', 'channels' => 6, 'channel_layout' => '5.1(side)', 'sample_rate' => '48000']
                    : ['index' => 1, 'codec_type' => 'audio', 'codec_name' => $audioCodec, 'channels' => 8, 'channel_layout' => '7.1', 'sample_rate' => '48000'],
            ],
        ];

        return $folder;
    }

    public function testADiscTitleBurnsInTheSelectedStreamOfTheTitleItOpens(): void
    {
        [$worker, $folder] = $this->discTitleBurnIn();

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        $command = $this->spawner->commands[0];
        self::assertSame([$folder, $folder], self::optionValues($command, '-i'), 'The subtitle opens no input of its own.');
        self::assertSame(
            ["[0:V:0]scale=1280:720:flags=bicubic[picture];[0:3]scale=1280:720[subtitle];[picture][subtitle]overlay=x='(W-w)/2':y='(H-h)/2':eof_action=pass:shortest=0[burned]"],
            self::optionValues($command, '-filter_complex'),
        );
        self::assertSame(['[burned]', '1:a:0'], self::optionValues($command, '-map'));
        self::assertSame([], $this->subtitleCommands, 'A bitmap disc subtitle is never extracted.');
    }

    public function testABurnInOnAHardwareWorkerRecordsASoftwareEncodeAtAdmissionAndCompletion(): void
    {
        $this->segmentEncoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::fromEncoderName('hevc_nvenc'));
        [$worker] = $this->discTitleBurnIn();

        $worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(['libx264'], self::optionValues($this->spawner->commands[0], '-c:v'));
        self::assertSame([false, false], [$this->admittedHardware, $this->completedHardware]);
        self::assertSame(['3220000'], self::optionValues($this->spawner->commands[0], '-b:v'));
        self::assertSame([3_220_000, 3_220_000], [$this->admittedBitrate, $this->completedBitrate]);
    }

    public function testAHardwareEncodeRecordsTheHardwareEncoderAndItsBitrateAtAdmissionAndCompletion(): void
    {
        $this->segmentEncoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::fromEncoderName('hevc_nvenc'), bitrateMultiplier: 1.5);

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame([true, true], [$this->admittedHardware, $this->completedHardware]);
        self::assertSame(['4200000'], self::optionValues($this->spawner->commands[0], '-b:v'));
        self::assertSame([4_200_000, 4_200_000], [$this->admittedBitrate, $this->completedBitrate]);
        self::assertSame(['hevc', 4_200_000], array_slice($this->describedOutput(), 0, 2));
    }

    /** @return iterable<string, array{string, float}> */
    public static function encodedFrameRates(): iterable
    {
        yield 'film' => ['24000/1001', 24000 / 1001];
        yield 'halved to the maximum' => ['60/1', 30.0];
        yield 'raised to one frame per second' => ['1/10', 1.0];
        yield 'not stated' => ['0/0', 0.0];
    }

    #[DataProvider('encodedFrameRates')]
    public function testAnEncodeJobStatesWhatItsEncodersWrite(string $source, float $encoded): void
    {
        $this->sourceFrameRate = $source;

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame(['h264', 3_220_000, $encoded, 'aac', 128_000], $this->describedOutput());
    }

    public function testAnEncodeJobWithoutAudioStatesNone(): void
    {
        $this->sourceHasAudio = false;

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame([null, 0], array_slice($this->describedOutput(), 3));
    }

    /**
     * Selects stream 3 of a DVD title for burn-in.
     *
     * @return array{TranscodeSessionSubscriber, string} a worker that resolves the subtitle, and the title's folder
     */
    private function discTitleBurnIn(): array
    {
        $folder = $this->useDiscSource(new DiscTitle(DiscFormat::Dvd, 1), 12.0);
        $this->subtitleStreams = [['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle', 'tags' => ['language' => 'eng']]];
        $this->sourceProbeOutput = $this->dvdTitleProbe(6.0);
        $this->selectEncode(str_repeat('e', 32), 's3', 'v1');
        $source = new VideoSourceMetadata(new Uuid(), (string) new PublicId(), $folder, 'VIDEO_TS', 0, 'application/octet-stream',
            str_repeat('e', 32), 'dvdvideo', 'mpeg2video', 0, [], 720, 480, 29.97, 12.0, discTitle: new DiscTitle(DiscFormat::Dvd, 1));
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturnCallback(static fn(PublicId $video, LibraryReadScope $scope, string $key): ?VideoSubtitleAsset => $key === 's3'
            ? new VideoSubtitleAsset($source, 's3', 'dvd_subtitle', 'embedded', 'v1', 3)
            : null);
        $preparation = $this->createMock(SubtitleAssetPreparationPort::class);
        $preparation->expects(self::never())->method('prepare');

        return [($this->workerForPolicy)(new MediaExecutionPolicy(new DeploymentProfile()), subtitles: new SubtitleBurnInResolver($inventory, $preparation)), $folder];
    }

    /** Resolves the session's video as a title of a DVD folder or Blu-ray backup in the library; returns the path FFmpeg opens. */
    private function useDiscSource(DiscTitle $title, float $duration): string
    {
        $path = $this->root . ($title->format === DiscFormat::Dvd ? '/Heat/VIDEO_TS' : '/Heat');
        mkdir($path, 0700, true);
        $this->sourceOverride = static fn(VideoSourceMetadata $file): VideoSourceMetadata => new VideoSourceMetadata(
            videoId: $file->videoId,
            publicId: $file->publicId,
            filePath: $path,
            filename: basename($path),
            size: 0,
            mimeType: 'application/octet-stream',
            hash: str_repeat('e', 32),
            containerFormat: $title->format === DiscFormat::Dvd ? 'dvdvideo' : 'mpegts',
            videoCodec: 'mpeg2video',
            videoStreamIndex: 0,
            audioStreams: [['streamIndex' => 1, 'codec' => 'ac3', 'channels' => 6]],
            width: 720,
            height: 480,
            framerate: 29.97,
            duration: $duration,
            libraryId: $file->libraryId,
            discTitle: $title,
        );

        return $path;
    }

    private function selectEncode(string $sourceHash, ?string $subtitleKey = null, ?string $subtitleRevision = null): void
    {
        $state = get_object_vars($this->job->getState());
        $state['presentationSelection'] = new PresentationSelection(
            'encode',
            $sourceHash,
            0,
            1,
            'mp4',
            str_repeat('f', 32),
            selectedSubtitleKey: $subtitleKey,
            subtitleRevision: $subtitleRevision,
        );
        $this->job = TranscodeJob::reconstitute(new TranscodeJobState(...$state));
        $this->current = $this->claim(1, 1);
    }

    /** @return array<string, mixed> */
    private function dvdTitleProbe(float $duration): array
    {
        return [
            'format' => ['format_name' => 'dvdvideo', 'start_time' => '0.000000', 'duration' => (string) $duration],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'mpeg2video', 'width' => 720, 'height' => 480,
                    'r_frame_rate' => '30000/1001', 'avg_frame_rate' => '30000/1001', 'pix_fmt' => 'yuv420p'],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'ac3', 'channels' => 6, 'sample_rate' => '48000'],
                ...$this->subtitleStreams,
            ],
        ];
    }

    private function encoder(): SegmentEncoder
    {
        return new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software('libx264'));
    }

    /**
     * @param list<string> $command
     * @return list<string> the value after each occurrence of the option
     */
    private static function optionValues(array $command, string $option): array
    {
        return array_map(static fn(int $index): string => $command[$index + 1], array_keys($command, $option, true));
    }

    /**
     * The media program a command runs, past the disc runtime's confinement launcher.
     *
     * @param list<string> $command
     */
    private static function confinedProgram(array $command): string
    {
        return $command[0] === NativeMediaCommand::CONFINEMENT_LAUNCHER
            ? $command[array_search('--', $command, true) + 1]
            : $command[0];
    }

    public function testAdmissionAndCompletionNameTheSourceHeightRatherThanTheOutputTierHeight(): void
    {
        $this->video->updateMetadata(height: 1080, width: 1920);
        $this->sourceProbeOutput = [
            'format' => ['duration' => $this->sourceDuration, 'format_name' => 'matroska,webm', 'start_time' => 0.0],
            'packets' => [],
            'streams' => [
                ['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1920, 'height' => 1080, 'r_frame_rate' => '0/0', 'has_b_frames' => 0],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000'],
            ],
        ];

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(1080, $this->admittedSourceHeight);
        self::assertSame(1080, $this->completedSourceHeight);
    }

    public function testCompletionPublishesActualCodecAndGenerationAndReleasesAllocation(): void
    {
        $this->spawner->cpuSeconds = 3.5;
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertNotNull($this->completedWork);
        self::assertSame(3.5, $this->completedWork[0]);
        self::assertGreaterThan(0.0, $this->completedWork[1]);
        self::assertNotSame([], $this->observedWork);
        self::assertSame(3.5, array_last($this->observedWork)[0]);
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
        self::assertStringEndsWith('/generation-1', $this->job->getOutputDirectory());
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('h264', $metadata['videoCodec']);
        self::assertSame('libx264', $metadata['videoEncoder']);
        self::assertSame(1, $metadata['generation']);
        self::assertSame('streaming_stereo', $metadata['audioProfile']['name']);
        self::assertSame(0, $this->allocations);
        self::assertSame(1, $this->releases);
    }

    public function testSelectedVideoEndpointControlsWorkerReadinessAndPublishedDuration(): void
    {
        $this->sourceProbeOutput = [
            'format' => ['format_name' => 'mov,mp4', 'start_time' => '0', 'duration' => '10'],
            'streams' => [
                ['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1280, 'height' => 720,
                    'start_time' => '0', 'duration' => '6', 'r_frame_rate' => '25/1'],
                ['codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000', 'duration' => '10'],
            ],
        ];
        $this->current = $this->claim(1, 1, 'paused', position: 6.0);
        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
        self::assertSame(6.0, $this->job->getProbeData()['duration']);
        self::assertSame(1, $this->job->getTotalSegments());
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(6.0, (float) $metadata['duration']);
        self::assertSame(0.0, (float) $metadata['startTime']);
    }

    public function testPausedSeekReapsOldProcessBeforeStartingReplacementAndCancelEndsIt(): void
    {
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase === 0) {
                $phase = 1;
                $this->current = $this->claim(2, 2, 'paused', AudioProfile::mobileMono());
            } elseif (count($this->spawner->commands) === 2 && $phase === 1) {
                $phase = 2;
                $this->current = $this->claim(2, 3, 'cancelled', AudioProfile::mobileMono());
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(2, $this->spawner->commands);
        self::assertSame(['spawn:1', 'kill:1', 'close:1', 'spawn:2'], array_slice($this->spawner->events, 0, 4));
        self::assertContains('cancelled', $this->observed);
        self::assertNotContains('failed', $this->observed);
        self::assertNotContains('complete', $this->observed);
        self::assertSame(0, $this->allocations);
        $second = $this->spawner->commands[1];
        self::assertStringContainsString('/generation-2/', array_last($second));
        self::assertSame('32000', $second[array_search('-b:a', $second, true) + 1]);
    }

    public function testDefaultAudioReachesInitialSeekReplacementAndRecoveredLaunches(): void
    {
        $this->sourceFrameRate = '25/1';
        $this->sourceAudioStreams = [
            ['index' => 4, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 1,
                'sample_rate' => '44100', 'channel_layout' => 'mono', 'disposition' => ['default' => 0]],
            ['index' => 7, 'codec_type' => 'audio', 'codec_name' => 'pcm_s16le', 'channels' => 6,
                'sample_rate' => '48000', 'channel_layout' => '5.1(side)', 'disposition' => ['default' => 1]],
        ];
        $this->sourceDuration = 60.0;
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase === 0) {
                $phase = 1;
                $this->current = $this->claim(2, 2, position: 24.0);
            } elseif (count($this->spawner->commands) === 2) {
                // The owning worker disappears after the replacement was launched.
                $this->current = null;
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(2, $this->spawner->commands);
        self::assertSame(TranscodeStatus::InProgress, $this->job->getStatus());
        $this->current = $this->claim(3, 3, position: 24.0);
        $this->spawner->onRunning = function (): void {
            $this->current = $this->claim(3, 4, 'cancelled', position: 24.0);
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(3, $this->spawner->commands);
        foreach ($this->spawner->commands as $index => $command) {
            self::assertContains('1:a:1', $command);
            self::assertNotContains('1:a:0', $command);
            $filters = $command[array_search('-af', $command, true) + 1];
            self::assertStringContainsString('pan=stereo', $filters);
            self::assertStringContainsString('0.1847*SL', $filters);
            self::assertStringContainsString('0.1847*SR', $filters);
            self::assertStringContainsString('equalizer', $filters);
            self::assertStringNotContainsString('aresample=48000', $filters);
            if ($index === 0) {
                self::assertNotContains('-ss', $command);
            } else {
                self::assertSame('6.000000', $command[array_search('-ss', $command, true) + 1]);
            }
        }
        $retained = VideoProbeResult::fromSerialized($this->job->getProbeData());
        self::assertSame(1, $retained->selectedAudioStreamOrdinal());
        self::assertSame(6, $retained->audioChannels);
        self::assertSame('pcm_s16le', $retained->audioCodec);
        self::assertSame('5.1(side)', $retained->audioChannelLayout);
        self::assertSame(48000, $retained->audioSampleRate);
        self::assertNotContains('failed', $this->observed);
        self::assertContains('cancelled', $this->observed);
        self::assertSame(0, $this->allocations);
    }

    public function testSparseProbeReachesInitialSeekReplacementAndRecoveredLaunches(): void
    {
        $this->sourceFrameRate = '1/10';
        $this->sourceDuration = 60.0;
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase === 0) {
                $phase = 1;
                $this->current = $this->claim(2, 2, position: 24.0);
            } elseif (count($this->spawner->commands) === 2) {
                // The owning worker disappears after the replacement was launched.
                $this->current = null;
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(2, $this->spawner->commands);
        self::assertSame(TranscodeStatus::InProgress, $this->job->getStatus());
        $this->current = $this->claim(3, 3, position: 24.0);
        $this->spawner->onRunning = function (): void {
            $this->current = $this->claim(3, 4, 'cancelled', position: 24.0);
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(3, $this->spawner->commands);
        foreach ($this->spawner->commands as $index => $command) {
            self::assertStringEndsWith('fps=1:start_time=0:round=up', $command[array_search('-vf', $command, true) + 1]);
            self::assertSame('0', $command[array_search('-bf:v', $command, true) + 1]);
            if ($index === 0) {
                self::assertNotContains('-ss', $command);
                self::assertNotContains('-noaccurate_seek', $command);
            } else {
                self::assertSame('6.000000', $command[array_search('-ss', $command, true) + 1]);
                self::assertContains('-noaccurate_seek', $command);
                self::assertStringStartsWith('atrim=start=0', $command[array_search('-af', $command, true) + 1]);
            }
        }
        self::assertNotContains('failed', $this->observed);
        self::assertContains('cancelled', $this->observed);
        self::assertSame(0, $this->allocations);
    }

    public function testVerifiedOriginReachesMediaAcrossSeekAndRecoveryWithoutEagerSubtitles(): void
    {
        $this->sourceFrameRate = '1/10';
        $this->sourceTimestampOrigin = 4.0;
        $this->sourceDuration = 60.0;
        $this->subtitleStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']];
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase === 0 && count($this->spawner->commands) >= 1) {
                $phase = 1;
                $this->current = $this->claim(2, 2, position: 24.0);
            } elseif ($phase === 1 && count($this->spawner->commands) >= 2) {
                $this->current = null;
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(2, $this->spawner->commands);
        $this->current = $this->claim(3, 3, position: 24.0);
        $this->spawner->onRunning = function (): void {
            if (count($this->spawner->commands) >= 3) {
                $this->current = $this->claim(3, 4, 'cancelled', position: 24.0);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(3, $this->spawner->commands);
        self::assertSame([], $this->subtitleCommands, 'An Off selection must not extract subtitles during seeks or recovery.');
        self::assertCount(2, $this->probeCommands);
        foreach ($this->probeCommands as $command) {
            self::assertSame(FFprobeArguments::video(VideoSourceInput::file($this->root . '/source')), $command);
        }
        foreach ($this->spawner->commands as $index => $command) {
            $sourceStart = $index === 0 ? 0.0 : 6.0;
            self::assertContains('-copyts', $command);
            self::assertSame('1', $command[array_search('-seek_timestamp', $command, true) + 1]);
            self::assertSame(sprintf('%.6f', -(4 + $sourceStart)), $command[array_search('-itsoffset', $command, true) + 1]);
            if ($index > 0) {
                $inputs = array_keys($command, '-i', true);
                $videoInput = array_slice($command, 0, $inputs[0] + 2);
                $audioInput = array_slice($command, $inputs[0] + 2, $inputs[1] - $inputs[0]);
                self::assertNotContains('-ss', $videoInput);
                self::assertNotContains('-ss', $audioInput);
                self::assertNotContains('-noaccurate_seek', $audioInput);
                self::assertNotContains('-noaccurate_seek', $command);
                self::assertStringStartsWith('atrim=start=0', $command[array_search('-af', $command, true) + 1]);
            }
            $metadata = json_decode(file_get_contents((array_last($command) |> dirname(...)) . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($sourceStart, (float) $metadata['startTime']);
            self::assertSame(60.0, (float) $metadata['duration']);
        }
        self::assertSame(4.0, $this->job->getProbeData()['sourceTimestampOrigin']);
        self::assertSame(60.0, $this->job->getProbeData()['duration']);
        self::assertNotContains('failed', $this->observed);
        self::assertSame(0, $this->allocations);
    }

    public function testLostOwnershipDuringPollingCannotPublishOrFailOrSave(): void
    {
        $this->spawner->running = true;
        $this->spawner->onRunning = function (): void {
            $this->current = null;
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame(['accepted'], $this->observed);
        self::assertSame(0, $this->savesAfterLoss);
        self::assertSame(0, $this->releases);
        self::assertSame(0, $this->allocations);
        self::assertContains('kill:1', $this->spawner->events);
    }

    public function testShutdownDuringLaunchRetiresCapturedAttemptBeforePolling(): void
    {
        $stopped = false;
        $polled = 0;
        $this->spawner->onSpawn = static function () use (&$stopped): void {
            $stopped = true;
        };
        $this->spawner->onRunning = static function () use (&$polled): void {
            ++$polled;
        };
        $this->worker->run($this->current, static function () use (&$stopped): bool {
            return $stopped;
        });
        self::assertSame(0, $polled);
        self::assertSame(['accepted'], $this->observed);
        self::assertContains('kill:1', $this->spawner->events);
        self::assertContains('close:1', $this->spawner->events);
        self::assertSame(0, $this->allocations);
    }

    public function testProbeOwnershipLossCannotLaunchEncoder(): void
    {
        $this->onDispatch = function (): void {
            $this->current = null;
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame([], $this->spawner->commands);
        self::assertSame(['accepted'], $this->observed);
        self::assertSame(0, $this->allocations);
    }

    public function testClosedMediaFragmentCannotPublishTruncatedInit(): void
    {
        $this->spawner->initBytes = pack('N', 12) . 'ftypisom' . pack('N', 100) . 'moov';
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertNotContains('ready', $this->observed);
        self::assertNotContains('complete', $this->observed);
        self::assertContains('failed', $this->observed);
        self::assertSame(0, $this->allocations);
    }

    public function testPauseAndResumeApplyCommittedDesiredRevisions(): void
    {
        $this->sourceDuration = 180.0;
        $this->current = $this->claim(1, 1, 'paused');
        $this->spawner->initialCount = 4;
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            ++$phase;
            if ($phase === 2) {
                $this->current = $this->claim(1, 2, 'running');
            } elseif ($phase === 3) {
                $this->current = $this->claim(1, 3, 'cancelled');
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(1, $this->spawner->commands);
        self::assertContains('signal-19:1', $this->spawner->events);
        self::assertContains('signal-18:1', $this->spawner->events);
        self::assertContains('kill:1', $this->spawner->events);
        self::assertContains('cancelled', $this->observed);
        self::assertNotContains('failed', $this->observed);
    }

    public function testShutdownDuringProbeReleasesWithoutFailureOrEncoderLaunch(): void
    {
        $stop = false;
        $this->onDispatch = static function () use (&$stop): void {
            $stop = true;
        };
        $this->worker->run($this->current, static function () use (&$stop): bool {
            return $stop;
        });
        self::assertSame([], $this->spawner->commands);
        self::assertSame(['accepted'], $this->observed);
        self::assertSame(1, $this->releases);
        self::assertSame(0, $this->allocations);
    }

    public function testCleanupFailureStillReleasesClaimAndAllocation(): void
    {
        $this->timer->throwOnClear = true;
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame(1, $this->releases);
        self::assertSame(0, $this->allocations);
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function databasePauses(): iterable
    {
        yield 'no answer while the source is probed' => ['probe', '57014', ['accepted', 'ready', 'complete']];
        yield 'no answer while the progress is written' => ['progress', '57014', ['accepted', 'ready', 'complete']];
        yield 'no answer while the source is read' => ['source', '57014', ['accepted', 'ready', 'complete']];
        yield 'an answer that the query is wrong' => ['progress', '42P01', ['accepted', 'failed']];
    }

    /**
     * A member's film does not stop for a database that gives no answer for a while.
     *
     * @param list<string> $observed
     */
    #[DataProvider('databasePauses')]
    public function testAnEncodeGoesOnWhileTheDatabaseGivesNoAnswer(string $step, string $state, array $observed): void
    {
        $failures = 0;
        $fail = static function () use (&$failures, $state): void {
            if (++$failures <= ($state === '57014' ? 3 : 1)) {
                throw new DriverException(new class('The fixture failed.', $state) extends AbstractException {}, null);
            }
        };
        if ($step === 'probe') {
            $this->onDispatch = function () use ($fail): void { $this->onRefresh ??= $fail; };
        } elseif ($step === 'source') {
            $this->sourceOverride = static function (VideoSourceMetadata $file) use ($fail): VideoSourceMetadata {
                $fail();

                return $file;
            };
        } else {
            $this->onFence = $fail;
        }
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame($observed, $this->observed);
        self::assertGreaterThan($state === '57014' ? 3 : 0, $failures);
        self::assertCount($state === '57014' ? 1 : 0, $this->spawner->commands, 'The encoder is not started again.');
        self::assertSame(1, $this->releases);
    }

    /** The player waits for the session, and nobody else records it. */
    public function testASessionWhoseReadinessGotNoAnswerIsRecordedInTheNextPass(): void
    {
        $failed = false;
        $this->onFence = function () use (&$failed): void {
            if (!$failed && array_last($this->observed) === 'ready') {
                $failed = true;
                throw new DriverException(new class('The fixture failed.', '57014') extends AbstractException {}, null);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertTrue($failed);
        self::assertSame('complete', array_last($this->observed));
        self::assertSame(SessionState::Active, $this->session->getSessionState());
    }

    /** Job listings show the reason to members. */
    public function testAFailureWithoutAnAnswerSaysSoInPlainWords(): void
    {
        $failure = new DriverException(new class('SQLSTATE[HY000]: General error: 7 could not receive data from server', '57014') extends AbstractException {}, null);
        self::assertSame('The database did not answer.', (new \ReflectionMethod(TranscodeSessionSubscriber::class, 'failureReason'))->invoke(null, $failure));
    }

    public function testFailedRenewalCannotAcceptOrAllocate(): void
    {
        $this->renewAllowed = false;
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame([], $this->observed);
        self::assertSame([], $this->spawner->commands);
        self::assertSame(0, $this->allocations);
    }

    public function testControlRevisionRaceDuringProgressReconcilesWithoutLosingSegments(): void
    {
        $fences = 0;
        $this->onFence = function () use (&$fences): void {
            if (++$fences === 2) {
                $this->current = $this->claim(1, 2);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertContains('complete', $this->observed);
        self::assertSame(1, $this->job->getCompletedSegments());
        self::assertSame(0, $this->allocations);
    }

    public function testASourceLinkRetargetedOutsideItsLibraryFailsTheSessionBeforeAnyFfmpegCommand(): void
    {
        $this->retargetSourceOutsideTheLibrary();

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame([], $this->probeCommands);
        self::assertSame([], $this->spawner->commands);
        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame('The source video is not available inside its library.', $this->observedErrors[1]);
        self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
        self::assertSame(1, $this->releases);
    }

    public function testAControlRevisionAtTheFenceDoesNotLoseTheSourceRefusal(): void
    {
        $this->retargetSourceOutsideTheLibrary();
        $fences = 0;
        $this->onFence = function () use (&$fences): void {
            if (++$fences === 1) {
                // A playback progress report commits a new desired revision while the failure persists.
                $this->current = $this->claim(1, 2);
            }
        };

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame(2, $fences, 'The refused failure is written once more under the refreshed claim.');
        self::assertSame([], $this->probeCommands);
        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
        self::assertSame('The source video is not available inside its library.', $this->job->getFailReason());
    }

    public function testControlRevisionDuringCompletionStillCompletesTheSealedGeneration(): void
    {
        $raced = false;
        $this->onFence = function () use (&$raced): void {
            if ($raced) {
                return;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getFilename() === 'generation.json'
                    && (json_decode((string) file_get_contents($file->getPathname()), true)['complete'] ?? false) === true) {
                    // A playback progress report commits a new desired revision while completion persists.
                    $this->current = $this->claim(1, 2);
                    $raced = true;
                }
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertTrue($raced);
        self::assertNotContains('failed', $this->observed);
        self::assertSame('complete', array_last($this->observed));
        self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
        self::assertSame(1, $this->releases);
    }

    public function testPositionProgressReleasesBufferThrottleAfterFarSeekWithoutNewGeneration(): void
    {
        $this->sourceDuration = 300.0;
        $this->current = $this->claim(1, 1, position: 180.0);
        $this->spawner->running = true;
        $polls = 0;
        $progressed = false;
        $this->spawner->onRunning = function () use (&$polls, &$progressed): void {
            ++$polls;
            $command = $this->spawner->commands[0];
            $directory = array_last($command) |> dirname(...);
            if ($polls === 1) {
                $this->spawner->publish(4);
            } elseif ($polls === 2) {
                $this->spawner->publish(16);
            }
            if (!$progressed && in_array('signal-19:1', $this->spawner->events, true)) {
                $progressed = true;
                $this->current = $this->claim(1, 2, position: 252.0);
            }
            if (in_array('signal-18:1', $this->spawner->events, true) || $polls > 12) {
                $this->current = $this->claim(1, 3, 'cancelled', position: 252.0);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertCount(1, $this->spawner->commands);
        self::assertContains('signal-19:1', $this->spawner->events);
        self::assertContains('signal-18:1', $this->spawner->events);
        self::assertContains('cancelled', $this->observed);
        self::assertSame(0, $this->allocations);
    }

    #[DataProvider('farSeekStarts')]
    public function testFarSeekPublishesActualGenerationTimelineOffset(string $rate, bool $knownEndpoint, float $sourceStart, string $coverage = 'confirmed', float $origin = 0.0): void
    {
        $this->localVideoPackets = $coverage === 'confirmed'
            ? array_map(static fn(int $tick): array => ['pts_time' => sprintf('%.6f', $origin + $tick / 24)], range(174 * 24, 181 * 24))
            : ($coverage === 'gap' ? [['pts_time' => '168'], ['pts_time' => '192']] : []);
        $this->localVideoProbeTimesOut = $coverage === 'timeout';
        $this->sourceProbeOutput = [
            'format' => ['format_name' => 'matroska,webm', 'start_time' => (string) $origin, 'duration' => '300'],
            'streams' => [
                [
                    'index' => 0, 'codec_type' => 'video', 'codec_name' => 'hevc',
                    'width' => 3840, 'height' => 2160, 'avg_frame_rate' => $rate,
                    'tags' => $knownEndpoint ? ['DURATION' => '00:05:00.000000000'] : [],
                ],
                ['index' => 1, 'codec_type' => 'audio', 'codec_name' => 'aac', 'channels' => 2, 'sample_rate' => '48000'],
            ],
        ];
        $this->current = $this->claim(1, 1, position: 180.0);
        $this->spawner->onRunning = function (): void {
            $command = $this->spawner->commands[0];
            $this->spawner->publish(4);
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertContains('ready', $this->observed);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $metadata['schemaVersion']);
        self::assertSame($sourceStart, (float) $metadata['startTime']);
        $command = $this->spawner->commands[0];
        self::assertSame(sprintf('%.6f', $sourceStart), $command[array_search('-ss', $command, true) + 1]);
        self::assertNotContains('-start_number', $command);
        $packetProbes = array_values(array_filter($this->probeCommands, static fn(array $command): bool => in_array('packet=pts_time', $command, true)));
        [$numerator, $denominator] = explode('/', $rate);
        if ($knownEndpoint && (float) $numerator / (float) $denominator >= 1.0) {
            self::assertCount(1, $packetProbes);
            self::assertContains(sprintf('%.6f%%%.6f', 174 + $origin, 181 + $origin), $packetProbes[0]);
        } else {
            self::assertSame([], $packetProbes);
        }
    }

    /** @return iterable<string, array{0: string, 1: bool, 2: float, 3?: string, 4?: float}> */
    public static function farSeekStarts(): iterable
    {
        // The cursor lies on its segment's start, so the generation starts a segment earlier.
        yield 'dense with selected video endpoint' => ['24/1', true, 174.0];
        yield 'dense with estimated duration' => ['24/1', false, 162.0];
        yield 'sparse with selected video endpoint' => ['1/10', true, 162.0];
        yield 'high average with a local held frame' => ['24/1', true, 162.0, 'gap'];
        yield 'missing local packets' => ['24/1', true, 162.0, 'missing'];
        yield 'local probe timeout' => ['24/1', true, 162.0, 'timeout'];
        yield 'container timestamp origin' => ['24/1', true, 174.0, 'confirmed', 10.0];
    }

    #[DataProvider('dvdCursorStarts')]
    public function testADvdTitleStartsAtTheSegmentOfItsCursorWhenItsPacketsCoverTheWayThere(string $coverage, float $position, float $sourceStart, string $interval): void
    {
        $this->useDiscSource(new DiscTitle(DiscFormat::Dvd, 1), 300.0);
        $this->sourceProbeOutput = $this->dvdTitleProbe(300.0);
        $this->selectEncode(str_repeat('e', 32));
        $this->localVideoPackets = $coverage === 'dense'
            ? array_map(static fn(int $tick): array => ['pts_time' => sprintf('%.6f', $tick * 1001 / 30000)], range(5210, 5530))
            : [['pts_time' => '172.000000'], ['pts_time' => '183.000000']];
        $this->current = $this->claim(1, 1, position: $position);
        $this->spawner->onRunning = function (): void {
            $this->spawner->publish(5);
        };

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertContains('ready', $this->observed);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($sourceStart, (float) $metadata['startTime']);
        $packetProbes = array_values(array_filter($this->probeCommands, static fn(array $command): bool => in_array('packet=pts_time', $command, true)));
        self::assertCount(1, $packetProbes);
        self::assertContains($interval, $packetProbes[0]);
        self::assertSame(['1'], self::optionValues($packetProbes[0], '-title'));
    }

    /**
     * A generation shows its first frame up to a second after its start, so a cursor less than a
     * second into its segment starts the generation a segment earlier.
     *
     * @return iterable<string, array{string, float, float, string}>
     */
    public static function dvdCursorStarts(): iterable
    {
        yield 'dense packets' => ['dense', 183.5, 180.0, '180.000000%184.500000'];
        yield 'a cursor just past its segment start' => ['dense', 180.2, 174.0, '174.000000%181.200000'];
        yield 'a held frame' => ['gap', 183.5, 162.0, '180.000000%184.500000'];
    }

    /**
     * The cursor at 33 s lies in the fourth segment of a generation that starts at 12 s; its runway
     * ends in the fifth.
     */
    #[DataProvider('runwayReadiness')]
    public function testAGenerationPastZeroIsFirstOfferedWithTheRunwayAfterItsCursorUnlessPaused(string $status, bool $readyWithCursorAlone): void
    {
        $this->sourceDuration = 180.0;
        $this->current = $this->claim(1, 1, $status, position: 33.0);
        $this->spawner->running = true;
        $polls = 0;
        $readyAtCursor = null;
        $readyWithRunway = null;
        $this->spawner->onRunning = function () use (&$polls, &$readyAtCursor, &$readyWithRunway): void {
            ++$polls;
            if ($polls === 1) {
                $this->spawner->publish(4);
            } elseif ($polls === 2) {
                $readyAtCursor = in_array('ready', $this->observed, true);
                $this->spawner->publish(5);
            } elseif ($polls === 3) {
                $readyWithRunway = in_array('ready', $this->observed, true);
            } else {
                $this->current = $this->claim(1, 2, 'cancelled', position: 33.0);
            }
        };

        $this->worker->run($this->current, static fn(): bool => false);

        self::assertSame($readyWithCursorAlone, $readyAtCursor);
        self::assertTrue($readyWithRunway);
        self::assertSame(['accepted', 'ready', 'cancelled'], $this->observed);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(12.0, (float) $metadata['startTime']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function runwayReadiness(): iterable
    {
        yield 'running' => ['running', false];
        yield 'paused' => ['paused', true];
    }

    public function testPausedSeekContinuesUntilTheRequestedFragmentIsClosed(): void
    {
        $this->assertPausedCursorPreroll(30.0, 180.0, 3, 2);
    }

    public function testPausedSeekAtEndOfFileWaitsForTheLastFragment(): void
    {
        $this->assertPausedCursorPreroll(30.0, 30.0, 3, 1);
    }

    /**
     * x264's default keyframe interval at 30 fps puts a keyframe every 8.333 s. A paused cursor at
     * 25 s copies from 16.667 s, one keyframe before its own, so its local cursor 25.0 - 16.667 lies a
     * float step below the end of the 8 333-tick first segment, where a browser places the seek.
     */
    public function testAPausedCopyOnASegmentEndHoldsOnlyOnceTheNextSegmentIsPublished(): void
    {
        $worker = $this->copyWorker();
        $this->useLongCopySource();
        $this->sourceProbeOutput['frames'] = array_map(
            static fn(int $index): array => ['best_effort_timestamp_time' => (string) round($index * 25 / 3, 3), 'key_frame' => 1],
            range(0, 14),
        );
        $this->spawner->segmentDurations = [8333, 8334];
        $this->current = $this->claim(1, 1, 'paused', position: 25.0);
        $this->spawner->running = true;
        $polls = 0;
        $heldBeforeNext = $readyBeforeNext = $heldWithNext = $readyWithNext = null;
        $this->spawner->onRunning = function () use (&$polls, &$heldBeforeNext, &$readyBeforeNext, &$heldWithNext, &$readyWithNext): void {
            ++$polls;
            if ($polls === 2) {
                $heldBeforeNext = in_array('signal-19:1', $this->spawner->events, true);
                $readyBeforeNext = in_array('ready', $this->observed, true);
                $this->spawner->publish(2);
            } elseif ($polls === 3) {
                $heldWithNext = in_array('signal-19:1', $this->spawner->events, true);
                $readyWithNext = in_array('ready', $this->observed, true);
            } elseif ($polls >= 4) {
                $this->current = $this->claim(1, 2, 'cancelled', position: 25.0);
            }
        };

        $worker->run($this->current, static fn(): bool => false);

        self::assertFalse($heldBeforeNext, 'The copy was held with the cursor on the end of the only published segment.');
        self::assertFalse($readyBeforeNext, 'The paused cursor was acknowledged before the segment that starts on it was published.');
        self::assertTrue($heldWithNext);
        self::assertTrue($readyWithNext);
        self::assertSame(['accepted', 'ready', 'cancelled'], $this->observed);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(16.667, (float) $metadata['startTime']);
    }

    public function testResumeDuringPrerollCannotPublishBeforeTheRequestedFragmentIsClosed(): void
    {
        $this->sourceDuration = 180.0;
        $this->current = $this->claim(1, 1, 'paused', position: 30.0);
        $this->spawner->running = true;
        $polls = 0;
        $readyBeforeTarget = false;
        $this->spawner->onRunning = function () use (&$polls, &$readyBeforeTarget): void {
            ++$polls;
            $command = $this->spawner->commands[0];
            $path = (array_last($command) |> dirname(...)) . '/track-0-seg-00004.m4s';
            if ($polls === 1) {
                file_put_contents($path . '.tmp', PublishedPresentationFixture::fragment());
            } elseif ($polls === 2) {
                $this->current = $this->claim(1, 2, 'running', position: 30.0);
            } elseif ($polls === 4) {
                $readyBeforeTarget = in_array('ready', $this->observed, true);
                $this->spawner->publish(4);
            } elseif ($polls >= 5) {
                $this->current = $this->claim(1, 3, 'cancelled', position: 30.0);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertFalse($readyBeforeTarget, 'Resuming advertised a rendition before its requested fragment was published.');
        self::assertSame(['accepted', 'ready', 'cancelled'], $this->observed);
        self::assertNotContains('signal-19:1', $this->spawner->events);
        self::assertCount(1, $this->spawner->commands);
        self::assertSame(0, $this->allocations);
    }

    public function testRunningGenerationPausesOnlyOnceItsRequestedCursorIsPublished(): void
    {
        $this->sourceDuration = 180.0;
        $this->current = $this->claim(1, 1, position: 12.0);
        $this->spawner->running = true;
        $polls = 0;
        $pausedBeforeTarget = false;
        $this->spawner->onRunning = function () use (&$polls, &$pausedBeforeTarget): void {
            ++$polls;
            $command = $this->spawner->commands[0];
            $directory = array_last($command) |> dirname(...);
            if ($polls === 1) {
                $this->spawner->publish(3);
            } elseif ($polls === 2) {
                $this->current = $this->claim(1, 2, 'paused', position: 30.0);
            } elseif ($polls === 4) {
                $pausedBeforeTarget = in_array('signal-19:1', $this->spawner->events, true);
                $this->spawner->publish(6);
            } elseif ($polls >= 6) {
                $this->current = $this->claim(1, 3, 'cancelled', position: 30.0);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertFalse($pausedBeforeTarget);
        self::assertContains('signal-19:1', $this->spawner->events);
        self::assertSame(['accepted', 'ready', 'ready', 'cancelled'], $this->observed);
        self::assertCount(1, $this->spawner->commands);
        self::assertSame(0, $this->allocations);
    }

    public function testLazySubtitleWorkerNormalizesTheVerifiedOriginExactlyOnce(): void
    {
        $input = $this->root . '/origin.srt';
        $source = $this->root . '/origin.mkv';
        file_put_contents($input, "1\n00:00:06,000 --> 00:00:08,000\nSource timed cue\n");
        $mux = new Process([
            '/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=size=16x16:rate=1/10:duration=40',
            '-i', $input, '-map', '0:v', '-map', '1:s', '-c:v', 'libx264', '-bf', '0', '-g', '1', '-c:s', 'srt', '-output_ts_offset', '4', $source,
        ]);
        $mux->mustRun();
        $probeProcess = new Process(FFprobeArguments::video(VideoSourceInput::file($source)));
        $probeProcess->mustRun();
        $probe = VideoProbeResult::fromProbeOutput(json_decode($probeProcess->getOutput(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(4.0, $probe->sourceTimestampOrigin);
        $output = $this->root . '/selected-subtitle.vtt';
        $payload = json_encode([
            'source' => $source, 'sourceIdentity' => SubtitleAssetPreparation::fingerprint($source),
            'output' => $output, 'format' => 'vtt', 'codec' => 'subrip', 'sidecar' => false,
            'streamIndex' => $probe->subtitleStreams[0]->index, 'origin' => $probe->sourceTimestampOrigin,
        ], JSON_THROW_ON_ERROR);
        new SubtitleAssetWorker()->handle($payload);
        $contents = file_get_contents($output);
        self::assertStringContainsString('00:06.000 --> 00:08.000', $contents);
        self::assertStringContainsString('Source timed cue', $contents);
        self::assertSame([], glob($this->root . '/*.part-*'));
    }

    public function testOffLeavesAllDiscoveredSubtitleTracksUnprepared(): void
    {
        foreach ([2, 3, 4] as $index) {
            $this->subtitleStreams[] = ['index' => $index, 'codec_type' => 'subtitle', 'codec_name' => 'subrip'];
        }
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame([], $this->subtitleCommands);
        self::assertSame(0, $this->subtitlePolls);
        foreach (['s2', 's3', 's4'] as $key) {
            self::assertFileDoesNotExist($this->job->getOutputDirectory() . '/subtitles/' . $key . '/full.vtt');
        }
        self::assertCount(3, $this->job->getProbeData()['subtitleStreams']);
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
    }

    public function testOffKeepsPauseAndCancelResponsiveWithoutStartingSubtitleHelpers(): void
    {
        $this->subtitleStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip', 'tags' => ['language' => 'eng']]];
        $this->subtitleDelay = 1000;
        $this->subtitleFails = true;
        $this->sourceDuration = 180.0;
        $this->spawner->initialCount = 4;
        $this->spawner->running = true;
        $polls = 0;
        $this->spawner->onRunning = function () use (&$polls): void {
            ++$polls;
            if ($polls === 1) {
                $this->current = $this->claim(1, 2, 'paused');
            } elseif ($polls >= 4) {
                $this->current = $this->claim(1, 3, 'cancelled');
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame([], $this->subtitleCommands);
        self::assertSame(0, $this->subtitlePolls);
        self::assertContains('signal-19:1', $this->spawner->events);
        self::assertContains('ready', $this->observed);
        self::assertContains('cancelled', $this->observed);
        self::assertNotContains('failed', $this->observed);
        self::assertFileDoesNotExist($this->job->getOutputDirectory() . '/subtitles/s2/full.vtt');
        self::assertSame(0, $this->allocations);
    }

    public function testSeekReplacesVideoGenerationWithoutStartingSubtitleHelpers(): void
    {
        $this->subtitleStreams = [['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'subrip']];
        $this->sourceDuration = 180.0;
        $this->spawner->running = true;
        $phase = 0;
        $this->spawner->onRunning = function () use (&$phase): void {
            if ($phase === 0) {
                $phase = 1;
                $this->current = $this->claim(2, 2, position: 24.0);
            } elseif (count($this->spawner->commands) === 2) {
                $this->current = $this->claim(2, 3, 'cancelled', position: 24.0);
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame([], $this->subtitleCommands);
        self::assertSame([], $this->subtitleStopped);
        self::assertCount(2, $this->spawner->commands);
        self::assertContains('kill:1', $this->spawner->events);
        self::assertStringEndsWith('/generation-2', $this->job->getOutputDirectory());
        self::assertContains('cancelled', $this->observed);
        self::assertNotContains('failed', $this->observed);
        self::assertSame(0, $this->allocations);
    }

    public function testVideoOnlyGenerationDoesNotAdvertiseOrMapAudio(): void
    {
        $this->sourceHasAudio = false;
        $this->worker->run($this->current, static fn(): bool => false);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertNull($metadata['audioCodec']);
        self::assertNotContains('-c:a', $this->spawner->commands[0]);
        self::assertNotContains('1:a:0', $this->spawner->commands[0]);
        self::assertCount(1, array_keys($this->spawner->commands[0], '-i', true));
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
    }

    public function testRequiredAudioAbsenceCannotAcknowledgeReadiness(): void
    {
        $this->spawner->publishAudio = false;
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame(['accepted', 'failed'], $this->observed);
        self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
    }

    #[DataProvider('publishedAudioTailLengths')]
    public function testSilentTailReadinessRequiresPublishedAudioAtTheRequestedCursor(bool $fullAudioTail): void
    {
        $this->sourceDuration = 14.0;
        $this->sourceFrameRate = '25/1';
        $this->current = $this->claim(1, 1, 'paused', position: 12.0);
        $this->spawner->onSpawn = function () use ($fullAudioTail): void {
            $command = $this->spawner->commands[0];
            $path = array_last($command);
            $directory = dirname($path);
            PublishedPresentationFixture::write($directory, 3, audio: true);
            $xml = new \DOMDocument();
            $xml->load($path);
            $xpath = new \DOMXPath($xml);
            $xpath->registerNamespace('m', 'urn:mpeg:dash:schema:mpd:2011');
            foreach (['video', 'audio'] as $kind) {
                $timelines = $xpath->query('//m:AdaptationSet[@contentType="' . $kind . '"]//m:SegmentTimeline');
                self::assertNotFalse($timelines);
                $timeline = $timelines->item(0);
                self::assertInstanceOf(\DOMElement::class, $timeline);
                while ($timeline->firstChild !== null) {
                    $timeline->removeChild($timeline->firstChild);
                }
                $durations = $kind === 'audio' && !$fullAudioTail ? [4000] : [6000, 6000, 2000];
                foreach ($durations as $duration) {
                    $point = $xml->createElementNS('urn:mpeg:dash:schema:mpd:2011', 'S');
                    $point->setAttribute('d', (string) $duration);
                    $timeline->appendChild($point);
                }
            }
            $xml->save($path);
        };
        $this->worker->run($this->current, static fn(): bool => false);
        if ($fullAudioTail) {
            self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
            self::assertSame(TranscodeStatus::Completed, $this->job->getStatus());
            self::assertSame(3, $this->job->getCompletedSegments());
            self::assertSame(12.0, $this->current->runtime->desired->position);
        } else {
            self::assertSame(['accepted', 'failed'], $this->observed);
            self::assertSame(TranscodeStatus::Failed, $this->job->getStatus());
        }
        self::assertSame(0, $this->allocations);
    }

    /** @return iterable<string, array{bool}> */
    public static function publishedAudioTailLengths(): iterable
    {
        yield 'published silence reaches cursor' => [true];
        yield 'audio ending before cursor stays unready' => [false];
    }

    public function testCompletionSettlesTheActualGenerationLocalCount(): void
    {
        $this->sourceDuration = 6.01;
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(1, $this->job->getTotalSegments());
        self::assertSame(1, $this->job->getCompletedSegments());
        self::assertSame(100.0, $this->job->getProgress());
    }

    public function testExactPausedEofAcceptsAShorterCompletedAudioTail(): void
    {
        $this->current = $this->claim(1, 1, 'paused', position: 6.0);
        $this->spawner->onSpawn = function (): void {
            $command = $this->spawner->commands[0];
            $path = array_last($command);
            $xml = new \DOMDocument();
            $xml->load($path);
            $xpath = new \DOMXPath($xml);
            $xpath->registerNamespace('m', 'urn:mpeg:dash:schema:mpd:2011');
            $points = $xpath->query('//m:AdaptationSet[@contentType="audio"]//m:S');
            self::assertNotFalse($points);
            $point = $points->item(0);
            self::assertInstanceOf(\DOMElement::class, $point);
            $point->setAttribute('d', '5989');
            $xml->save($path);
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertSame(['accepted', 'ready', 'complete'], $this->observed);
        self::assertSame(6.0, $this->current->runtime->desired->position);
    }

    public function testDynamicClockIsCapturedBeforeReadiness(): void
    {
        $this->sourceDuration = 180.0;
        $this->spawner->running = true;
        $this->spawner->onRunning = function (): void {
            if (in_array('ready', $this->observed, true)) {
                $this->current = $this->claim(1, 2, 'cancelled');
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2026-10-22T00:00:00Z', $metadata['nativeAvailabilityStartTime']);
        self::assertSame(['accepted', 'ready', 'cancelled'], $this->observed);
    }

    private function assertPausedCursorPreroll(float $position, float $duration, int $target, int $start): void
    {
        $this->sourceDuration = $duration;
        $this->current = $this->claim(1, 1, 'paused', position: $position);
        $this->spawner->running = true;
        $polls = 0;
        $pausedBeforeTarget = false;
        $readyBeforeTarget = false;
        $pausedWithTarget = false;
        $readyWithTarget = false;
        $this->spawner->onRunning = function () use (&$polls, &$pausedBeforeTarget, &$readyBeforeTarget, &$pausedWithTarget, &$readyWithTarget, $target, $position): void {
            ++$polls;
            $command = $this->spawner->commands[0];
            $directory = array_last($command) |> dirname(...);
            $path = $directory . sprintf('/track-0-seg-%05d.m4s', $target + 1);
            if ($polls === 1) {
                file_put_contents($path . '.tmp', PublishedPresentationFixture::fragment());
            } elseif ($polls === 3) {
                $pausedBeforeTarget = in_array('signal-19:1', $this->spawner->events, true);
                $readyBeforeTarget = in_array('ready', $this->observed, true);
                $this->spawner->publish($target + 1, $this->sourceDuration <= $position);
            } elseif ($polls === 4) {
                $pausedWithTarget = in_array('signal-19:1', $this->spawner->events, true);
                $readyWithTarget = in_array('ready', $this->observed, true);
            } elseif ($polls >= 6) {
                $this->current = $this->claim(1, 2, 'cancelled');
            }
        };
        $this->worker->run($this->current, static fn(): bool => false);
        self::assertFalse($pausedBeforeTarget, 'The encoder paused with only preroll and an unfinished target fragment.');
        self::assertFalse($readyBeforeTarget, 'A paused cursor was acknowledged before its fragment was published.');
        self::assertTrue($pausedWithTarget, 'Closed cursor fragments must allow pause without publishing future fragments.');
        self::assertTrue($readyWithTarget, 'A published paused cursor must acknowledge readiness without future coverage.');
        self::assertSame(['accepted', 'ready', 'cancelled'], $this->observed);
        self::assertSame(0, $this->allocations);
        self::assertSame(1, $this->releases);
        $metadata = json_decode(file_get_contents($this->job->getOutputDirectory() . '/generation.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($start * 6.0, (float) $metadata['startTime']);
    }

    private function claim(int $generation, int $revision, string $status = 'running', ?AudioProfile $profile = null, float $position = 0.0, ?AacImplementation $implementation = null): TranscodeExecutionClaim
    {
        return new TranscodeExecutionClaim(
            new TranscodeRuntimeSnapshot(
                $this->job->getId(),
                $this->session->getId(),
                'request',
                new DesiredTranscodeState($profile ?? AudioProfile::streamingStereo(), $status, $position, presentationSelection: $this->job->getPresentationSelection(), aacImplementation: $implementation),
                $revision,
                0,
                $generation,
                'pending',
                null,
                null,
                true,
            ),
            new MediaWorkerIdentity('test', str_repeat('a', 32), 'media', 1),
            str_repeat('b', 64),
        );
    }

    /** The stored path stays in the library but becomes a link to a file outside it. */
    private function retargetSourceOutsideTheLibrary(): void
    {
        $outside = $this->root . '-outside';
        mkdir($outside, 0700);
        file_put_contents($outside . '/film.mkv', 'source');
        unlink($this->root . '/source');
        self::assertTrue(symlink($outside . '/film.mkv', $this->root . '/source'));
    }

    private function claimMatches(TranscodeExecutionClaim $claim): bool
    {
        return $this->current !== null && $claim->runtime->generation === $this->current->runtime->generation
            && $claim->runtime->desiredRevision === $this->current->runtime->desiredRevision;
    }
}

final class VideoExecutionSpawner implements ProcessSpawnerInterface
{
    /** @var list<list<string>> */
    public array $commands = [];
    /** @var list<string> */
    public array $events = [];
    public bool $running = false;
    public int $initialCount = 1;
    public ?bool $publishAudio = null;
    /** @var list<int> the 1 kHz durations of the first published segments */
    public array $segmentDurations = [];
    public string $initBytes = "\0\0\0\x0cftypisom\0\0\0\x08moov";
    public ?Closure $onRunning = null;
    public ?Closure $onSpawn = null;
    public float $cpuSeconds = 0.0;

    public function spawn(array $command): mixed
    {
        $this->commands[] = $command;
        $pid = count($this->commands);
        $this->events[] = 'spawn:' . $pid;
        $directory = array_last($command) |> dirname(...);
        $this->publish($this->initialCount);
        ($this->onSpawn)?->__invoke();
        return $pid;
    }
    public function publish(int $count, ?bool $complete = null): void
    {
        $command = array_last($this->commands);
        $directory = array_last($command) |> dirname(...);
        PublishedPresentationFixture::write($directory, $count, $this->publishAudio ?? array_any($command, static fn(string $argument): bool => preg_match('/^1:a:[0-9]+$/D', $argument) === 1), $complete ?? !$this->running, durations: $this->segmentDurations);
        file_put_contents($directory . '/init-0.mp4', $this->initBytes);
    }
    public function status(mixed $handle): array
    {
        ($this->onRunning)?->__invoke();
        return ['state' => $this->running ? 'running' : 'exited', 'exitCode' => 0, 'stdout' => '', 'stderr' => '', 'error' => null, 'cpuSeconds' => $this->cpuSeconds];
    }
    public function signal(mixed $pid, string $signal): void
    {
        $this->events[] = ($signal === 'stop' ? 'kill:' : 'signal-' . ($signal === 'pause' ? '19' : '18') . ':') . $pid;
    }
    public function close(mixed $resource): float
    {
        $this->events[] = 'close:' . $resource;
        return $this->cpuSeconds;
    }
}

final class VideoExecutionRenewalTimer implements LoopLockRenewalTimerInterface
{
    public bool $throwOnClear = false;
    public function tick(int $intervalMs, Closure $callback): int
    {
        return 1;
    }
    public function clear(int $id): void
    {
        if ($this->throwOnClear) {
            throw new \RuntimeException('Timer cleanup failed.');
        }
    }
}

/** Resolves sources as the Catalog does, then lets a test replace the resolved source. */
final readonly class DiscSourceVideoPort implements VideoPortInterface
{
    /** @param Closure(): ((Closure(VideoSourceMetadata): VideoSourceMetadata)|null) $override */
    public function __construct(
        private VideoPortInterface $videos,
        private Closure $override,
    ) {
    }

    public function getSourceMetadata(PublicId $publicId, LibraryReadScope $scope): ?VideoSourceMetadata
    {
        $source = $this->videos->getSourceMetadata($publicId, $scope);
        $override = ($this->override)();

        return $source === null || $override === null ? $source : $override($source);
    }

    public function findByPublicId(PublicId $publicId): ?Video
    {
        return $this->videos->findByPublicId($publicId);
    }

    public function isVisibleByPublicId(PublicId $publicId, LibraryReadScope $scope): bool
    {
        return $this->videos->isVisibleByPublicId($publicId, $scope);
    }

    public function findByUuid(Uuid $id): ?Video
    {
        return $this->videos->findByUuid($id);
    }

    public function libraryIds(Uuid $id): array
    {
        return $this->videos->libraryIds($id);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Model\User;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieVideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoPlacementEntity;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadYieldReason;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\DownloadFileMetadata;
use App\Download\Application\Service\EstimateKeys;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\ScoreBasis;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Download\Infrastructure\Worker\DownloadEncodeThreads;
use App\Download\Infrastructure\Worker\DownloadEstimateExecutor;
use App\Download\Infrastructure\Worker\DownloadJobExecutor;
use App\Download\Infrastructure\Worker\DownloadSampling;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Library\Infrastructure\Doctrine\Entity\LibraryFileIndexEntity;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Worker\NativeExecutionClient;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\CopiedAudioRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadSubtitles;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineDownloadEncode;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineEncodeAdapter;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Worker\HoldingNativeExecutionClient;
use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A download child's run against the real native daemon and the image's FFmpeg: its slot taken back
 * during the audio, a chunk, the join and the checksum, its worker stopped, and its resumes. The
 * slot here yields once the child submitted the step's command to the daemon, or once the row shows
 * the checksum stage.
 */
final class DownloadYieldTest extends TestCase
{
    private const string SLOT = 'media-video-0';
    private const string NAMESPACE = 'baander.app:workers';

    private string $directory;
    /** @var resource|null */
    private $daemon = null;
    private int $generation = 0;
    /** The arguments of the last command the download child submitted, joined by spaces. */
    private string $submitted = '';
    private Connection $connection;
    private OfflineDownloadRepositoryInterface $downloads;
    private DownloadEstimateRepositoryInterface $estimates;
    private DownloadJobExecutor $executor;
    private DownloadEstimateExecutor $estimator;

    protected function setUp(): void
    {
        parent::setUp();
        if (!extension_loaded('posix') || !is_readable('/proc/self/stat')) {
            self::markTestSkipped('Requires the native CI image with ext-posix and Linux process observations.');
        }
        $this->directory = sys_get_temp_dir() . '/baander-download-yield-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->directory . '/library', 0700, true);
        $this->startDaemon();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->downloads = self::getContainer()->get(OfflineDownloadRepositoryInterface::class);
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->directory . '/capabilities.json');
        $modes = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];
        $snapshots->publish(EncoderProfile::software(), 1.0, 'worker-baander', new QualifiedDownloadEncoders(str_repeat('f', 32), [
            new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => $modes]),
        ]));
        $container = self::getContainer();
        $this->estimates = $container->get(DownloadEstimateRepositoryInterface::class);
        $encode = new OfflineEncodeAdapter($snapshots, new OfflineDownloadEncode(
            $container->get(VideoPortInterface::class),
            $container->get(SystemSettingsPortInterface::class),
            new AacImplementationProbe('/usr/bin/ffmpeg'),
            new ChunkPlanner(chunkSeconds: 2.0, tailChunkSeconds: 1.0),
            new DownloadCommandBuilder(),
            new OfflineMuxer(),
            new HdrSideDataProbe(),
            new SampleEncoder(new SourceVideoBytes(cacheDirectory: $this->directory . '/storage/downloads/sources'), new DownloadCommandBuilder(), new OfflineMuxer(), new VmafScorer()),
            new DownloadSubtitles($container->get(VideoSubtitleInventoryPort::class), $container->get(LibraryMediaFilesInterface::class)),
            new CopiedAudioRate(),
        ));
        $sampling = new DownloadSampling($encode, $this->estimates, new EstimateKeys($encode));
        $eligibility = $container->get(DownloadEligibility::class);
        $threads = new DownloadEncodeThreads($container->get(SystemSettingsPortInterface::class), new DeploymentProfile(videoEncoderSlots: 8), cpus: 6);
        $this->executor = new DownloadJobExecutor($this->downloads, $eligibility, $encode, $threads, $sampling, $container->get(StorageAdmission::class), $container->get(DownloadFilesInterface::class), $container->get(DownloadFileMetadata::class), new NullLogger(), $this->directory . '/storage');
        $this->estimator = new DownloadEstimateExecutor($this->estimates, $eligibility, $sampling, $threads, new NullLogger(), $this->directory . '/storage');
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        if (is_resource($this->daemon)) {
            proc_terminate($this->daemon);
            $deadline = microtime(true) + 2;
            while (proc_get_status($this->daemon)['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            proc_terminate($this->daemon, SIGKILL);
            proc_close($this->daemon);
        }
        if (isset($this->directory)) {
            new Filesystem()->remove($this->directory);
        }
        parent::tearDown();
    }

    public function testAYieldAtEachStepPausesTheDownloadOnceItsCommandExitedAndTheResumesMakeOneValidFile(): void
    {
        $download = $this->download();
        $work = $this->directory . '/storage/downloads/' . $download->getPublicId()->toString() . '/work';
        $steps = [
            'audio' => $this->runs('-c:a'),
            'a chunk' => $this->runs('chunk-00001.mp4.part'),
            'the join' => $this->runs('chunks.ffconcat'),
            'the checksum' => fn (): bool => $this->downloads->findById($download->getId())?->getStage() === PreparationStage::Checksum,
        ];
        $firstChunk = null;
        foreach ($steps as $step => $when) {
            $this->runDownload($download, $when);

            self::assertSame([DownloadState::Paused, 'live_playback'], $this->stateOf($download), 'A yield during ' . $step . ' pauses the download.');
            self::assertSame([], $this->daemonChildren(), 'The command of ' . $step . ' exited before the child let go.');
            $this->assertTheNextLiveChildRunsOnTheSlot();
            if ($step === 'a chunk') {
                self::assertStringContainsString(' -filter_threads 3 -threads 3 ', $this->submitted, 'One download slot on six CPUs leaves the chunk three threads.');
                self::assertFileExists($work . '/chunk-00000.mp4', 'The chunk closed before the yield is kept.');
                self::assertFileDoesNotExist($work . '/chunk-00001.mp4.part');
                $firstChunk = fileinode($work . '/chunk-00000.mp4');
            }
            if ($step === 'the join') {
                self::assertSame($firstChunk, fileinode($work . '/chunk-00000.mp4'), 'A resume encodes no closed chunk again.');
            }
        }

        $this->runDownload($download, static fn (): bool => false);

        $ready = $this->downloads->findById($download->getId());
        $file = $this->directory . '/storage/downloads/' . $download->getPublicId()->toString() . '/' . DownloadJobExecutor::FILE;
        self::assertSame(DownloadState::Ready, $ready?->getDownloadState());
        self::assertSame(hash_file('sha256', $file), $ready->getState()->sha256);
        self::assertSame(filesize($file), $ready->getState()->fileBytes);
        self::assertSame([['video', 200], ['audio', null]], $this->streams($file), 'One file with every frame and the audio track.');
        self::assertDirectoryDoesNotExist($work, 'The ready download keeps only its file.');
    }

    public function testAHoldKeepsTheChunksCommandStoppedAndTheChecksumWaitingAndTheReleasedDownloadFinishes(): void
    {
        $download = $this->download();
        $holds = [
            'chunk' => $this->runs('chunk-00001.mp4.part'),
            'checksum' => fn (): bool => $this->downloads->findById($download->getId())?->getStage() === PreparationStage::Checksum,
        ];
        $from = [];
        $observed = [];
        $holdWhen = function () use ($holds, &$from, &$observed): bool {
            foreach ($holds as $step => $when) {
                if (!isset($from[$step]) && $when()) {
                    $from[$step] = microtime(true);
                }
            }
            $holding = array_any($from, static fn (float $start): bool => microtime(true) - $start < 1.0);
            if ($holding && isset($from['chunk']) && !isset($from['checksum'])) {
                $observed[] = [microtime(true) - $from['chunk'], ...($this->daemonCommand() ?? ['gone', 0])];
            }

            return $holding;
        };
        $started = microtime(true);

        $this->runDownload($download, static fn (): bool => false, holdWhen: $holdWhen);

        self::assertSame(['chunk', 'checksum'], array_keys($from));
        $settled = array_values(array_filter($observed, static fn (array $sample): bool => $sample[0] >= 0.2));
        self::assertNotSame([], $settled);
        $states = array_column($settled, 1) |> array_unique(...) |> array_values(...);
        $cpuTicks = array_column($settled, 2) |> array_unique(...);
        self::assertSame(['T'], $states, 'The held chunk\'s FFmpeg is stopped.');
        self::assertCount(1, $cpuTicks, 'A stopped FFmpeg spends no CPU time.');
        self::assertGreaterThanOrEqual(1.0, microtime(true) - $from['checksum'], 'The checksum waited out its hold.');
        self::assertGreaterThanOrEqual(2.0, microtime(true) - $started);
        self::assertSame([DownloadState::Ready, null], $this->stateOf($download));
        $file = $this->directory . '/storage/downloads/' . $download->getPublicId()->toString() . '/' . DownloadJobExecutor::FILE;
        self::assertSame([['video', 200], ['audio', null]], $this->streams($file));
        self::assertSame([], $this->daemonChildren());
    }

    public function testADownloadThatEndsOrBecomesReadyAdmitsTheDownloadsWaitingForItsStorage(): void
    {
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => ['download.storage_limit_gb' => 1]]), 200);
        $member = $this->member();
        $departing = $this->member();
        $completing = $this->download($member);
        $ending = $this->download($departing);
        $waiting = [$this->download($member), $this->download($member)];
        $this->reserve($completing, 0.6, 'slot', '-4 minutes');
        $this->reserve($ending, 0.3, 'slot', '-3 minutes');
        $this->reserve($waiting[0], 0.3, 'storage', '-2 minutes');
        $this->reserve($waiting[1], 0.3, 'storage', '-1 minute');
        self::getContainer()->get(LibraryAccessPortInterface::class)->revoke($departing->getId(), $this->library()->getId());

        $this->runDownload($ending, static fn (): bool => false);

        self::assertSame([DownloadState::Cancelled, 'access_revoked'], $this->stateOf($ending));
        self::assertSame([[DownloadState::Queued, 'slot'], [DownloadState::Queued, 'storage']], array_map($this->stateOf(...), $waiting), 'The ended download\'s reservation admits the first waiting download.');

        $this->runDownload($completing, static fn (): bool => false);

        self::assertSame([DownloadState::Ready, null], $this->stateOf($completing));
        self::assertSame([DownloadState::Queued, 'slot'], $this->stateOf($waiting[1]), 'The ready download holds only its file\'s size.');
    }

    public function testAYieldOrAStopDuringAHoldEndsTheStoppedCommandAndTheSlotServesTheNextChild(): void
    {
        foreach (['yield' => [DownloadState::Paused, 'live_playback'], 'stop' => [DownloadState::Queued, 'slot']] as $ending => $state) {
            $download = $this->download(seconds: 40);
            $from = null;
            $holdWhen = function () use (&$from): bool {
                if ($from === null && str_contains($this->submitted, 'chunk-00001.mp4.part')) {
                    $from = microtime(true);
                }

                return $from !== null;
            };
            $endWhen = static function () use (&$from): bool {
                return $from !== null && microtime(true) - $from >= 0.5;
            };

            $this->runDownload(
                $download,
                $ending === 'yield' ? $endWhen : static fn (): bool => false,
                $ending === 'stop' ? $endWhen : null,
                $holdWhen,
            );

            self::assertSame($state, $this->stateOf($download), 'A ' . $ending . ' during a hold.');
            self::assertSame([], $this->daemonChildren(), 'The stopped command of a ' . $ending . ' was killed before the child let go.');
            $this->assertTheNextLiveChildRunsOnTheSlot();
        }
    }

    public function testAStoppingWorkerQueuesTheDownloadAndTheNextWorkerFinishesItFromTheClosedChunks(): void
    {
        // Twenty chunks: the child asks about the worker's stop once a second, so the stop stays asked once it came.
        $download = $this->download(seconds: 40);
        $work = $this->directory . '/storage/downloads/' . $download->getPublicId()->toString() . '/work';
        $stopping = static fn (): bool => is_file($work . '/chunk-00001.mp4');

        $this->runDownload($download, static fn (): bool => false, $stopping);

        self::assertSame([DownloadState::Queued, 'slot'], $this->stateOf($download));
        self::assertSame([], $this->daemonChildren());
        $this->assertTheNextLiveChildRunsOnTheSlot();

        $this->runDownload($download, static fn (): bool => false);

        self::assertSame([DownloadState::Ready, null], $this->stateOf($download));
    }

    public function testTheClaimableDownloadsAreLapsedThenPausedThenQueuedOnesInQueueOrder(): void
    {
        $member = $this->member();
        $queuedFirst = $this->download($member);
        $paused = $this->download($member);
        $lapsed = $this->download($member);
        $held = $this->download($member);
        $storage = $this->download($member);
        $original = $this->download($member, DownloadSelection::original());
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'paused', reason = 'live_playback' WHERE id = ?", [$paused->getId()->toString()]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'preparing', reason = NULL, lease_holder = 'gone', lease_expires_at = CURRENT_TIMESTAMP - interval '1 second' WHERE id = ?", [$lapsed->getId()->toString()]);
        $this->connection->executeStatement("UPDATE offline_downloads SET state = 'preparing', reason = NULL, lease_holder = 'live', lease_expires_at = CURRENT_TIMESTAMP + interval '1 minute' WHERE id = ?", [$held->getId()->toString()]);
        $this->connection->executeStatement("UPDATE offline_downloads SET reason = 'storage' WHERE id = ?", [$storage->getId()->toString()]);

        $claimable = array_map(static fn (Uuid $id): string => $id->toString(), $this->downloads->claimable(10));

        self::assertSame([$lapsed->getId()->toString(), $paused->getId()->toString(), $queuedFirst->getId()->toString()], $claimable);
        self::assertNotContains($original->getId()->toString(), $claimable);
    }

    public function testAnEstimateYieldsToLivePlaybackAndCompletesLaterWithAllItsSamples(): void
    {
        $member = $this->member();
        [$video, $path] = $this->source(12);
        $estimate = DownloadEstimate::request($member->getId(), $video->getId(), 'sample-key', 'cache-key', new EstimateRequest(
            new SourcePin($video->getHash(), (int) filesize($path), (int) filemtime($path)),
            self::qualityLevel(),
            'vmaf_v1.0.16_3d0h',
        ));
        $this->estimates->add($estimate);
        $samples = $this->directory . '/storage/downloads/estimates/' . $estimate->getPublicId()->toString();

        $this->runDownload($estimate, $this->runs('sample-01.mp4'));

        $yielded = $this->estimates->findById($estimate->getId());
        self::assertSame([EstimateState::Queued, null], [$yielded?->getEstimateState(), $yielded?->getReason()]);
        self::assertSame([0], array_keys(self::sampleRecords($samples)), 'The sample finished before the yield is kept.');
        self::assertSame([], $this->daemonChildren());
        $this->assertTheNextLiveChildRunsOnTheSlot();

        $this->runDownload($estimate, static fn (): bool => false);

        $ready = $this->estimates->findById($estimate->getId());
        self::assertSame(EstimateState::Ready, $ready?->getEstimateState());
        self::assertSame([3, 'vmaf_v1.0.16_3d0h', ScoreBasis::Sdr], [$ready->getResult()?->samples, $ready->getResult()->model, $ready->getResult()->basis]);
        self::assertGreaterThan(80.0, $ready->getResult()->meanScore);
        self::assertDirectoryDoesNotExist($samples, 'A measured estimate keeps no samples.');
    }

    public function testAQualityDownloadWithoutAnEstimateMeasuresItsSamplesThenReservesTwiceItsSizeAndAMarginBeforeItsAudio(): void
    {
        // Converted audio: Matroska gives a copied AAC track no rate, and the estimate then prices it at the conversion rate.
        $download = $this->download(selection: self::qualityLevel(), seconds: 12, audioCodec: 'ac3');
        $directory = $this->directory . '/storage/downloads/' . $download->getPublicId()->toString();

        $this->runDownload($download, $this->runs('sample-01.mp4'));

        self::assertSame([DownloadState::Paused, 'live_playback'], $this->stateOf($download));
        self::assertSame(PreparationStage::Sampling, $this->downloads->findById($download->getId())?->getStage());
        self::assertSame([0], array_keys(self::sampleRecords($directory . '/work/samples')), 'A yield during sampling keeps the finished sample.');

        $this->runDownload($download, $this->runs('-c:a'));

        $sampled = $this->downloads->findById($download->getId());
        $estimate = $sampled?->getEstimate();
        self::assertNotNull($estimate);
        self::assertSame([3, 'vmaf_v1.0.16_3d0h'], [$estimate->samples, $estimate->model]);
        self::assertSame([PreparationStage::Audio, OfflineDownload::reservationFor($estimate->estimatedBytes)], [$sampled->getStage(), $sampled->getState()->reservedBytes]);
        $kept = $this->connection->fetchOne("SELECT result FROM download_estimates WHERE user_id = ? AND state = 'ready'", [$download->getUserId()->toString()]);
        self::assertEquals($estimate->toArray(), json_decode((string) $kept, true), 'The measured estimate is kept for the member\'s next request; jsonb orders its keys.');

        $this->runDownload($download, static fn (): bool => false);

        $ready = $this->downloads->findById($download->getId());
        self::assertSame(DownloadState::Ready, $ready?->getDownloadState());
        self::assertEqualsWithDelta(1.0, $estimate->estimatedBytes / $ready->getState()->fileBytes, 0.25, sprintf('Estimated %d bytes for a file of %d.', $estimate->estimatedBytes, $ready->getState()->fileBytes));
    }

    private static function qualityLevel(): DownloadSelection
    {
        return DownloadSelection::converted('source', 'h264', RateMode::Quality, 3, [1]);
    }

    /** @return array<int, mixed> the sample records the directory keeps, by sample */
    private static function sampleRecords(string $directory): array
    {
        $records = json_decode((string) @file_get_contents($directory . '/samples.json'), true);

        return is_array($records) ? $records['samples'] : [];
    }

    /**
     * Runs the download or the estimate in this process as its media child would, on the next
     * generation of the slot and through the client that keeps a held child's commands stopped.
     *
     * @param Closure(): bool $yieldWhen
     * @param ?Closure(): bool $stopWhen
     * @param ?Closure(): bool $holdWhen
     */
    private function runDownload(OfflineDownload|DownloadEstimate $download, Closure $yieldWhen, ?Closure $stopWhen = null, ?Closure $holdWhen = null): void
    {
        $this->submitted = '';
        $slot = new class ($yieldWhen, $holdWhen ?? static fn (): bool => false) implements DownloadSlotInterface {
            private ?DownloadYieldReason $reason = null;

            /**
             * @param Closure(): bool $when
             * @param Closure(): bool $hold
             */
            public function __construct(private readonly Closure $when, private readonly Closure $hold)
            {
            }

            public function yieldReason(): ?DownloadYieldReason
            {
                return $this->reason ??= ($this->when)() ? DownloadYieldReason::LivePlayback : null;
            }

            public function held(): bool
            {
                return ($this->hold)();
            }
        };
        ProcessExecutor::configureNativeExecution(new HoldingNativeExecutionClient($this->recording($this->client(NativeMediaCommand::BACKGROUND_NICENESS)), $slot));
        try {
            $executor = $download instanceof DownloadEstimate ? $this->estimator : $this->executor;
            $executor->run($download->getId(), 'media-child-' . $this->generation, $slot, $stopWhen ?? static fn (): bool => false);
        } finally {
            ProcessExecutor::configureNativeExecution(null);
        }
    }

    private function assertTheNextLiveChildRunsOnTheSlot(): void
    {
        $live = $this->client();
        self::assertTrue($live->handshake()['ready'] ?? false, 'The daemon still admits work.');
        $handle = $live->submit(['ffmpeg', '-version'], 10);
        $deadline = microtime(true) + 5;
        do {
            $result = $live->inspect($handle);
            usleep(10_000);
        } while ($result['state'] !== 'exited' && microtime(true) < $deadline);
        self::assertSame(0, $result['exitCode']);
        self::assertTrue($live->release($handle));
    }

    /** @return Closure(): bool true once the child submitted a command whose arguments hold the marker */
    private function runs(string $marker): Closure
    {
        return fn (): bool => str_contains($this->submitted, $marker);
    }

    /** The client, keeping the arguments of each command it submits. */
    private function recording(NativeExecutionClient $client): NativeExecutionClientInterface
    {
        $record = function (array $argv): void {
            $this->submitted = implode(' ', $argv);
        };

        return new readonly class ($client, $record) implements NativeExecutionClientInterface {
            /** @param Closure(list<string>): void $record */
            public function __construct(private NativeExecutionClient $client, private Closure $record)
            {
            }

            public function handshake(): array
            {
                return $this->client->handshake();
            }

            public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
            {
                $handle = $this->client->submit($argv, $executionTimeoutSeconds, $attempt);
                ($this->record)($argv);

                return $handle;
            }

            public function inspect(NativeExecutionHandle $handle): array
            {
                return $this->client->inspect($handle);
            }

            public function signal(NativeExecutionHandle $handle, string $signal): array
            {
                return $this->client->signal($handle, $signal);
            }

            public function release(NativeExecutionHandle $handle): bool
            {
                return $this->client->release($handle);
            }
        };
    }

    /** @return array{string, int}|null the state and the CPU ticks of the daemon's running command */
    private function daemonCommand(): ?array
    {
        $daemon = proc_get_status($this->daemon)['pid'];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
            $stat = (string) @file_get_contents($path);
            $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
            if (($fields[1] ?? null) === (string) $daemon && $fields[0] !== 'Z') {
                return [$fields[0], (int) $fields[11] + (int) $fields[12]];
            }
        }

        return null;
    }

    /** @return list<string> the argument lines of the daemon's running children */
    private function daemonChildren(): array
    {
        $daemon = proc_get_status($this->daemon)['pid'];
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $path) {
            $stat = (string) @file_get_contents($path);
            $fields = explode(' ', substr($stat, (int) strrpos($stat, ')') + 2));
            $arguments = (string) @file_get_contents(dirname($path) . '/cmdline');
            if (($fields[1] ?? null) === (string) $daemon && $fields[0] !== 'Z' && $arguments !== '') {
                $children[] = str_replace("\0", ' ', $arguments);
            }
        }

        return $children;
    }

    /** A native client for the slot under its next generation, as each new child of the slot is. */
    private function client(?int $niceness = null): NativeExecutionClient
    {
        return new NativeExecutionClient($this->directory . '/native.sock', self::NAMESPACE, str_repeat('a', 32), 1, self::SLOT, ++$this->generation, new DeploymentProfile(), $niceness);
    }

    /** Gives a queued download a reservation in gigabytes, what it waits for and when it was queued. */
    private function reserve(OfflineDownload $download, float $gigabytes, string $reason, string $queued): void
    {
        $this->connection->executeStatement(
            'UPDATE offline_downloads SET reserved_bytes = ?, reason = ?, queued_at = ? WHERE id = ?',
            [(int) ($gigabytes * 1024 ** 3), $reason, new DateTimeImmutable($queued)->format('Y-m-d H:i:s.uP'), $download->getId()->toString()],
        );
    }

    /** @return array{DownloadState, ?string} */
    private function stateOf(OfflineDownload $download): array
    {
        $row = $this->connection->fetchAssociative('SELECT state, reason FROM offline_downloads WHERE id = ?', [$download->getId()->toString()]);
        self::assertIsArray($row);

        return [DownloadState::from($row['state']), $row['reason']];
    }

    /** @return list<array{string, ?int}> each stream's type and, for the video, its frame count */
    private function streams(string $file): array
    {
        $result = ProcessExecutor::exec(['/usr/bin/ffprobe', '-v', 'error', '-count_frames', '-show_entries', 'stream=codec_type,nb_read_frames', '-of', 'json', $file], 60);
        self::assertSame(0, $result['code'], $result['error']);
        $streams = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR)['streams'];

        return array_map(static fn (array $stream): array => [$stream['codec_type'], $stream['codec_type'] === 'video' ? (int) $stream['nb_read_frames'] : null], $streams);
    }

    private function download(?User $member = null, ?DownloadSelection $selection = null, int $seconds = 8, string $audioCodec = 'aac'): OfflineDownload
    {
        $member ??= $this->member();
        [$video, $path] = $this->source($seconds, $audioCodec);
        $download = OfflineDownload::request(
            $member->getId(),
            $this->device($member),
            $video->getId(),
            $selection ?? DownloadSelection::converted('source', 'h264', RateMode::Bitrate, 400_000, [1]),
            new SourcePin($video->getHash(), (int) filesize($path), (int) filemtime($path)),
            Uuid::generate()->toString(),
        );
        $this->downloads->add($download);

        return $download;
    }

    private ?LibraryEntity $library = null;

    private function member(): User
    {
        $member = $this->createTestUser();
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($member->getId(), $this->library()->getId());

        return $member;
    }

    private function library(): LibraryEntity
    {
        if ($this->library === null) {
            $this->library = new LibraryEntity('Downloads', 'downloads-' . (random_bytes(8) |> bin2hex(...)), $this->directory . '/library', 'movie', 'local');
            $this->entityManager->persist($this->library);
            $this->entityManager->flush();
        }

        return $this->library;
    }

    /**
     * A film with a keyframe each second and one audio track, AAC unless named, in the members' library.
     *
     * @return array{VideoEntity, string}
     */
    private function source(int $seconds, string $audioCodec = 'aac'): array
    {
        $library = $this->library();
        $relativePath = (random_bytes(4) |> bin2hex(...)) . '-film.mkv';
        $path = $library->getPath() . '/' . $relativePath;
        $result = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=s=320x240:r=25:d=' . $seconds, '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:d=' . $seconds,
            '-c:v', 'libx264', '-g', '25', '-keyint_min', '25', '-sc_threshold', '0', '-pix_fmt', 'yuv420p',
            '-c:a', $audioCodec, '-b:a', '96k', $path,
        ], 120);
        self::assertSame(0, $result['code'], $result['error']);
        $hash = random_bytes(8) |> bin2hex(...);
        $video = new VideoEntity(new PublicId(), $path, $hash);
        $video->setDuration($seconds);
        $video->setWidth(320);
        $video->setHeight(240);
        $video->setProbe([
            'containerFormat' => 'matroska,webm',
            'videoCodec' => 'h264',
            'videoStreamIndex' => 0,
            'width' => 320,
            'height' => 240,
            'duration' => (float) $seconds,
            'pixFmt' => 'yuv420p',
            'audioStreams' => [['streamIndex' => 1, 'codec' => $audioCodec, 'channels' => 1, 'language' => 'eng', 'title' => 'Tone', 'isDefault' => true]],
            'subtitleStreams' => [],
        ]);
        $movie = new MovieEntity(new PublicId(), $library, 'Download yield film');
        $placement = VideoPlacement::create($library->getId(), $video->getId(), $relativePath, [], movieId: $movie->getId());
        $entity = new VideoPlacementEntity($library, $video, $placement->getState());
        $entity->movie = $movie;
        $index = new LibraryFileIndexEntity(Uuid::v7(), $library->getId(), $path, $hash, (int) filesize($path), 'mkv', time(), new DateTimeImmutable());
        foreach ([$video, $movie, new MovieVideoEntity($movie, $video), $entity, $index] as $persisted) {
            $this->entityManager->persist($persisted);
        }
        $this->entityManager->flush();

        return [$video, $path];
    }

    private function device(User $member): PublicId
    {
        $device = new PublicId();
        $this->connection->insert('devices', [
            'id' => Uuid::v7()->toString(),
            'public_id' => $device->toString(),
            'user_id' => $member->getId()->toString(),
            'device_id' => Uuid::v4()->toString(),
            'created_at' => '2026-12-17 12:00:00+00',
        ]);

        return $device;
    }

    private function startDaemon(): void
    {
        $environment = [...getenv(), 'BAANDER_NATIVE_SOCKET' => $this->directory . '/native.sock',
            'BAANDER_WORKER_NAMESPACE' => self::NAMESPACE, 'BAANDER_WORKER_BOOT_ID' => str_repeat('a', 32), 'BAANDER_WORKER_LEASE_EPOCH' => '1'];
        $daemon = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/worker-native.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->directory . '/daemon.log', 'a'], 2 => ['file', $this->directory . '/daemon.log', 'a']], $pipes, null, $environment);
        self::assertIsResource($daemon);
        $this->daemon = $daemon;
        $deadline = microtime(true) + BlockedLockWait::LONGEST_SECONDS;
        while (!file_exists($this->directory . '/native.sock') && microtime(true) < $deadline && proc_get_status($daemon)['running']) {
            usleep(10_000);
        }
        self::assertFileExists($this->directory . '/native.sock', (string) @file_get_contents($this->directory . '/daemon.log'));
    }
}

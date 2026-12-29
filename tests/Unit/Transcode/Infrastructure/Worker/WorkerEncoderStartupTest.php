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
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadEncoderQualification;
use App\Transcode\Infrastructure\FFmpeg\HardwareCapabilitiesProber;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use App\Transcode\Infrastructure\Worker\WorkerEncoderStartup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A media worker publishes its live encoder snapshot while its download encoder qualification still
 * waits for a command, and admits download work once the qualification published the download
 * encoders. The native peer holds the qualification's first command until the test lets it go and
 * fails every other command, so the qualification ends, with no encoder qualified, once it may.
 */
final class WorkerEncoderStartupTest extends TestCase
{
    private string $directory;
    private HeldCommandPeer $peer;
    private WorkerEncoderCapabilitiesSnapshotStore $snapshots;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-encoder-startup-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/ffmpeg', 'an FFmpeg build');
        $this->peer = new HeldCommandPeer();
        $this->snapshots = new WorkerEncoderCapabilitiesSnapshotStore($this->directory . '/worker-encoder-capabilities.json');
    }

    protected function tearDown(): void
    {
        ProcessExecutor::configureNativeExecution(null);
        touch($this->directory . '/release');
        new Filesystem()->remove($this->directory);
    }

    public function testTheLiveSnapshotIsPublishedWhileTheDownloadQualificationWaitsForACommand(): void
    {
        $startup = $this->begin($this->qualification());

        $snapshot = $this->snapshots->read();
        self::assertNotNull($snapshot, 'The live encoder is published.');
        self::assertSame('libx265', $snapshot->profile->encoder);
        self::assertNull($snapshot->download);
        self::assertFalse($startup->downloadsQualified());
        self::assertCount(1, $this->peer->submitted, 'The qualification waits for its first command.');

        $this->peer->letGo();
        $startup->advance();

        self::assertTrue($startup->downloadsQualified());
        self::assertSame(hash_file('xxh128', $this->directory . '/ffmpeg'), $this->snapshots->read()?->download?->ffmpegBuild);
    }

    public function testACachedQualificationPublishesTheDownloadEncodersWithTheLiveSnapshot(): void
    {
        $this->peer->letGo();
        $this->begin($this->qualification());
        $commands = count($this->peer->submitted);

        $startup = $this->begin($this->qualification());

        self::assertTrue($startup->downloadsQualified());
        self::assertCount($commands, $this->peer->submitted, 'The second start reads the cache.');
        self::assertNotNull($this->snapshots->read()?->download);
    }

    /** @return iterable<string, array{bool}> */
    public static function qualifications(): iterable
    {
        yield 'catching only a command timeout' => [false];
        yield 'catching every exception around its commands' => [true];
    }

    #[DataProvider('qualifications')]
    public function testACancelledQualificationStopsItsCommandAndPublishesAndCachesNothing(bool $catchesEverything): void
    {
        $startup = $this->begin($this->qualification($catchesEverything));

        $startup->cancel();

        self::assertSame([1 => ['stop']], $this->peer->signals, 'The command it waited for is stopped.');
        self::assertSame([1], $this->peer->released);
        self::assertCount(1, $this->peer->submitted, 'No other command starts.');
        self::assertFalse($startup->downloadsQualified());
        self::assertNull($this->snapshots->read()?->download);
        self::assertSame([], glob($this->directory . '/qualification/*'), 'Nothing is cached, and the check removed its files.');
    }

    public function testALiveSnapshotThatCannotBePublishedCancelsTheQualification(): void
    {
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $authority->method('assertActive')->willThrowException(new \RuntimeException('Media authority lost.'));

        try {
            $this->begin($this->qualification(), $authority);
            self::fail('The start-up publishes nothing without authority.');
        } catch (\RuntimeException $error) {
            self::assertSame('Media authority lost.', $error->getMessage());
        }

        self::assertSame([1 => ['stop']], $this->peer->signals, 'The command it waited for is stopped.');
        self::assertSame([1], $this->peer->released);
        self::assertCount(1, $this->peer->submitted, 'No other command starts.');
        self::assertNull($this->snapshots->read());
        self::assertSame([], glob($this->directory . '/qualification/*'), 'Nothing is cached, and the check removed its files.');
    }

    public function testAHoldStopsTheAwaitedCommandAndTheQualificationUntilItEnds(): void
    {
        $startup = $this->begin($this->qualification());
        $this->peer->letGo();

        $startup->hold(true);
        $startup->hold(true);
        $startup->advance();

        self::assertSame([1 => ['pause']], $this->peer->signals, 'The command it waits for is stopped once.');
        self::assertFalse($startup->downloadsQualified(), 'The qualification goes no further while held.');
        self::assertCount(1, $this->peer->submitted);

        $startup->hold(false);
        $startup->advance();

        self::assertSame([1 => ['pause', 'resume']], $this->peer->signals);
        self::assertTrue($startup->downloadsQualified());
    }

    public function testACancelWhileHeldStopsAndReleasesTheAwaitedCommand(): void
    {
        $startup = $this->begin($this->qualification());
        $startup->hold(true);

        $startup->cancel();

        self::assertSame([1 => ['pause', 'stop']], $this->peer->signals);
        self::assertSame([1], $this->peer->released);
        self::assertCount(1, $this->peer->submitted, 'No other command starts.');
        self::assertFalse($startup->downloadsQualified());
        self::assertSame([], glob($this->directory . '/qualification/*'), 'Nothing is cached, and the check removed its files.');
    }

    public function testTheMediaLoopStartsLiveWorkButNoDownloadUntilTheDownloadEncodersArePublished(): void
    {
        file_put_contents($this->directory . '/child.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/launches', $argv[1] . "\n", FILE_APPEND | LOCK_EX);
            $deadline = microtime(true) + 10;
            while (!is_file(__DIR__ . '/release') && microtime(true) < $deadline) {
                usleep(10000);
            }
            PHP);
        $job = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(fn (): array => $this->launches() === [] ? [$job] : []);
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturn([]);
        $downloads = $this->createStub(DownloadWorkSourceInterface::class);
        $downloads->method('claimable')->willReturnCallback(fn (): array => in_array('download', $this->launches(), true) ? [] : [new DownloadWorkItem(Uuid::generate()->toString())]);
        $downloads->method('slotLimit')->willReturn(1);
        $runner = new MediaWorkerRunner(
            $video,
            $audio,
            $this->createStub(DiscMenuSessionStoreInterface::class),
            $downloads,
            $this->createStub(PagePictureBatchesInterface::class),
            $this->createStub(MediaWorkerAuthorityInterface::class),
            new InMemoryMediaSlotRecord(),
            new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0),
            $this->directory . '/child.php',
            pendingCadenceSeconds: 0.05,
            downloadQuietSeconds: 0.0,
        );
        $runner->awaitDownloadEncoders($this->begin($this->qualification()));
        $heldSince = null;
        $launchesWhileHeld = null;
        $deadline = microtime(true) + 5;

        $runner->run(function () use (&$heldSince, &$launchesWhileHeld, $deadline): bool {
            $launches = $this->launches();
            if ($launchesWhileHeld === null && $launches !== []) {
                // Several pending passes, any of which would admit the download if it did not wait.
                $heldSince ??= microtime(true);
                if (microtime(true) - $heldSince >= 0.5 || in_array('download', $launches, true)) {
                    $launchesWhileHeld = $launches;
                    $this->peer->letGo();
                }
            }

            return in_array('download', $launches, true) || microtime(true) >= $deadline;
        });

        self::assertSame(['video'], $launchesWhileHeld, 'Live work starts while the download encoders are qualified, and no download does.');
        self::assertSame(['video', 'download'], $this->launches());
        self::assertSame([1 => ['pause', 'resume']], $this->peer->signals, 'The live start held the qualification until it started.');
        self::assertNotNull($this->snapshots->read()?->download);
    }

    private function begin(DownloadEncoderQualification $qualification, ?MediaWorkerAuthorityInterface $authority = null): WorkerEncoderStartup
    {
        $prober = $this->createStub(HardwareCapabilitiesProber::class);
        $prober->method('probeForWorker')->willReturn(EncoderProfile::software());
        $prober->method('getBitrateMultiplier')->willReturn(1.0);

        return WorkerEncoderStartup::begin($prober, $qualification, $this->snapshots, $authority ?? $this->createStub(MediaWorkerAuthorityInterface::class), 'boot:1', $this->peer);
    }

    private function qualification(bool $catchesEverything = false): DownloadEncoderQualification
    {
        $arguments = [new DeploymentProfile(), new NullLogger(), $this->directory . '/ffmpeg', $this->directory . '/ffmpeg', $this->directory . '/qualification'];

        return $catchesEverything
            ? new class (...$arguments) extends DownloadEncoderQualification {
                protected function exec(array $command): array
                {
                    try {
                        return parent::exec($command);
                    } catch (\Throwable $error) {
                        return ['code' => -1, 'output' => '', 'error' => $error->getMessage()];
                    }
                }
            }
            : new DownloadEncoderQualification(...$arguments);
    }

    /** @return list<string> the kind of each child the runner launched, in order */
    private function launches(): array
    {
        $log = $this->directory . '/launches';

        return is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) ?: [] : [];
    }
}

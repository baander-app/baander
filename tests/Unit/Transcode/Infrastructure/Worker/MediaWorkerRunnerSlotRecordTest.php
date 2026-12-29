<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\DTO\AudioRenditionRuntimeSnapshot;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Infrastructure\Worker\DoctrineMediaSlotRecord;
use App\Transcode\Infrastructure\Worker\MediaSlotRecordInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\ConnectionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The runner writes its children to the slot record at the end of each step that launched, parked,
 * granted or reaped one, and once more when it drained them. The children here record their launch
 * and wait for a release file of their key.
 */
final class MediaWorkerRunnerSlotRecordTest extends TestCase
{
    private string $directory;
    private InMemoryMediaSlotRecord $record;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-media-slot-record-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/child.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/launches', $argv[2] . "\n", FILE_APPEND | LOCK_EX);
            $deadline = microtime(true) + 10;
            while (!is_file(__DIR__ . '/release-' . $argv[2]) && microtime(true) < $deadline) {
                usleep(10000);
            }
            PHP);
        $this->record = new InMemoryMediaSlotRecord();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testEachStepThatLaunchesOrReapsWritesTheChildrenOnce(): void
    {
        $jobs = [self::videoJob(), self::videoJob()];
        $track = new AudioRenditionInput('track', 'source.flac', '/media/source.flac', AudioRenditionFormat::Opus, 128000, '/media/derived');
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 1), $jobs, [$track]);
        [$first, $second] = [$jobs[0]->jobId->toString(), $jobs[1]->jobId->toString()];

        try {
            $runner->prepare();
            $this->stepUntil($runner, fn (): bool => count($this->launches()) === 3);
            for ($pass = 0; $pass < 5; ++$pass) {
                $runner->step(static fn (): bool => false);
            }

            self::assertCount(1, $this->record->writes, 'One write takes the three launches of the step, and steps without a change write nothing.');
            self::assertSame(self::sorted([
                ['video', $first, $jobs[0]->sessionId->toString(), 'media-video-0', 1],
                ['video', $second, $jobs[1]->sessionId->toString(), 'media-video-1', 1],
                ['audio', $track->key(), null, 'media-audio-0', 1],
            ]), $this->record->write(0));

            touch($this->directory . '/release-' . $first);
            $this->stepUntil($runner, fn (): bool => count($this->record->writes) === 2);

            self::assertSame(self::sorted([
                ['video', $second, $jobs[1]->sessionId->toString(), 'media-video-1', 1],
                ['audio', $track->key(), null, 'media-audio-0', 1],
            ]), $this->record->write(1), 'The reaped child left the record.');
        } finally {
            $runner->drain();
        }
        self::assertSame([], $this->record->write(count($this->record->writes) - 1), 'The drained worker holds no slot.');
    }

    public function testAWriteTheDatabaseDidNotTakeIsNotRetriedWithinTheRetryInterval(): void
    {
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), [self::videoJob()], retrySeconds: 3600.0);
        $this->record->answers = [false];

        try {
            $runner->prepare();
            $this->stepUntil($runner, fn (): bool => $this->launches() !== []);
            for ($pass = 0; $pass < 5; ++$pass) {
                $runner->step(static fn (): bool => false);
            }
            self::assertCount(1, $this->record->writes);
        } finally {
            $runner->drain();
        }
    }

    public function testAWriteTheDatabaseDidNotTakeIsRetriedOnceTheRetryIntervalPassed(): void
    {
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), [self::videoJob()], retrySeconds: 0.05);
        $this->record->answers = [false];

        try {
            $runner->prepare();
            $this->stepUntil($runner, fn (): bool => count($this->record->writes) === 2);
            usleep(100_000);
            $runner->step(static fn (): bool => false);
        } finally {
            $runner->drain();
        }

        self::assertCount(3, $this->record->writes, 'The refused write, its retry and the drained set.');
        self::assertSame($this->record->write(0), $this->record->write(1));
        self::assertSame([], $this->record->write(2));
    }

    /**
     * A connection whose writes keep failing while the worker's authority holds: each try logs one
     * warning and closes the connection, which resets a transaction nesting level that a failed
     * BEGIN left raised, and the runner tries once per retry interval instead of on every step.
     */
    public function testARecordWhoseWritesKeepFailingIsTriedOncePerIntervalWithOneWarningATry(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        // Two tries in 1.5 s of steps, and the drain's one.
        $connection->expects(self::exactly(3))->method('transactional')->willThrowException(
            new ConnectionException(new class ('server closed the connection unexpectedly', '08006') extends AbstractException {}, null),
        );
        $connection->expects(self::exactly(3))->method('close');
        $logger = new BufferingLogger();
        $record = new DoctrineMediaSlotRecord($connection, new MediaWorkerIdentity('baander.app:workers', str_repeat('a', 32), 'media', 1), $logger);
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), [self::videoJob()], record: $record);

        try {
            $runner->prepare();
            $this->stepUntil($runner, fn (): bool => $this->launches() !== []);
            $until = microtime(true) + 1.5;
            while (microtime(true) < $until) {
                $runner->step(static fn (): bool => false);
                usleep((int) (MediaWorkerRunner::REAP_INTERVAL_SECONDS * 1e6));
            }
            self::assertSame([LogLevel::WARNING, LogLevel::WARNING], array_column($logger->cleanLogs(), 0), 'One warning for each of the two tries in 1.5 s.');
        } finally {
            $runner->drain();
        }
    }

    public function testAConstraintViolationOfTheRecordStopsTheStep(): void
    {
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), [self::videoJob()]);
        $this->record->violation = new \RuntimeException('two children on one native client');

        try {
            $runner->prepare();
            $this->expectExceptionMessage('two children on one native client');
            $this->stepUntil($runner, static fn (): bool => false);
        } finally {
            $runner->drain();
            self::assertFalse($runner->holdsDescendants());
        }
    }

    public function testADrainReapsEveryChildEvenWhenItsWriteIsNotTaken(): void
    {
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), [self::videoJob()]);
        $runner->prepare();
        $this->stepUntil($runner, fn (): bool => $this->launches() !== []);
        $this->record->answers = [false];

        $runner->drain();

        self::assertFalse($runner->holdsDescendants());
        self::assertCount(2, $this->record->writes);
        self::assertSame([], $this->record->write(1), 'One try: the rows it leaves stop counting once the lease expires.');
    }

    public function testPreparationRemovesTheRowsOfEarlierLaunchesOnlyUnderAuthority(): void
    {
        $authority = $this->createStub(MediaWorkerAuthorityInterface::class);
        $authority->method('assertActive')->willThrowException(new \RuntimeException('authority lost'));
        $runner = $this->runner(new DeploymentProfile(), [], authority: $authority);

        try {
            $runner->prepare();
            self::fail('The worker has no authority.');
        } catch (\RuntimeException $error) {
            self::assertSame('authority lost', $error->getMessage());
        }

        self::assertSame(0, $this->record->removals);
        $this->runner(new DeploymentProfile(), [])->prepare();
        self::assertSame(1, $this->record->removals);
    }

    public function testAWorkerThatCannotRemoveTheRowsOfEarlierLaunchesNeverReportsReadiness(): void
    {
        $this->record->removalFailure = new \RuntimeException('database refused the delete');
        $video = $this->createMock(TranscodeExecutionOwnershipPort::class);
        $video->expects(self::never())->method('pending');
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $runner = new MediaWorkerRunner($video, $audio, $this->createStub(DiscMenuSessionStoreInterface::class), $this->createStub(DownloadWorkSourceInterface::class), $this->createStub(PagePictureBatchesInterface::class), $this->createStub(MediaWorkerAuthorityInterface::class), $this->record, new DeploymentProfile());

        $this->expectExceptionMessage('database refused the delete');
        $runner->run(static fn (): bool => false, static function (): void {
            self::fail('A worker that left rows of earlier launches reported readiness.');
        });
    }

    /**
     * @param list<TranscodeRuntimeSnapshot> $videos pending until their child launched
     * @param list<AudioRenditionInput>      $tracks pending until their child launched
     */
    private function runner(
        DeploymentProfile $profile,
        array $videos,
        array $tracks = [],
        ?MediaWorkerAuthorityInterface $authority = null,
        ?MediaSlotRecordInterface $record = null,
        float $retrySeconds = 1.0,
    ): MediaWorkerRunner
    {
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturnCallback(fn (int $limit): array => $limit === 1 ? [] : array_values(array_filter(
            $videos,
            fn (TranscodeRuntimeSnapshot $job): bool => !in_array($job->jobId->toString(), $this->launches(), true),
        )));
        $audio = $this->createStub(AudioRenditionRuntimePort::class);
        $audio->method('pending')->willReturnCallback(fn (int $limit): array => $limit === 1 ? [] : (array_map(
            static fn (AudioRenditionInput $track): AudioRenditionRuntimeSnapshot => new AudioRenditionRuntimeSnapshot($track->key(), $track, 'pending', 0, null, null, null),
            array_filter($tracks, fn (AudioRenditionInput $track): bool => !in_array($track->key(), $this->launches(), true)),
        ) |> array_values(...)));

        return new MediaWorkerRunner(
            $video,
            $audio,
            $this->createStub(DiscMenuSessionStoreInterface::class), $this->createStub(DownloadWorkSourceInterface::class),
            $this->createStub(PagePictureBatchesInterface::class),
            $authority ?? $this->createStub(MediaWorkerAuthorityInterface::class),
            $record ?? $this->record,
            $profile,
            $this->directory . '/child.php',
            authorityCadenceSeconds: $retrySeconds,
        );
    }

    /** @param Closure(): bool $done */
    private function stepUntil(MediaWorkerRunner $runner, Closure $done): void
    {
        $deadline = microtime(true) + 5;
        while (!$done()) {
            if (microtime(true) >= $deadline) {
                self::fail('The runner did not get there in time.');
            }
            $runner->step(static fn (): bool => false);
            usleep(20000);
        }
    }

    /** @return list<string> the keys of the launched children, in launch order */
    private function launches(): array
    {
        $log = $this->directory . '/launches';

        return is_file($log) ? (file($log, FILE_IGNORE_NEW_LINES) ?: []) : [];
    }

    /**
     * @param list<array{string, string, ?string, ?string, ?int}> $holders
     * @return list<array{string, string, ?string, ?string, ?int}>
     */
    private static function sorted(array $holders): array
    {
        sort($holders);

        return $holders;
    }

    private static function videoJob(): TranscodeRuntimeSnapshot
    {
        return new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
    }
}

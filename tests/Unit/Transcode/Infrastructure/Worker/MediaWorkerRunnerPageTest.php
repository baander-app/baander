<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Transcode\Infrastructure\PagePicture\InMemoryPagePictureBatches;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\AudioRenditionRuntimePort;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\Document\PagePictureSource;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Infrastructure\Worker\MediaWorkerAuthorityInterface;
use App\Transcode\Infrastructure\Worker\MediaWorkerRunner;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** The page slot of the media worker, with children that record their launch and wait for a release file. */
final class MediaWorkerRunnerPageTest extends TestCase
{
    private string $directory;
    private InMemoryPagePictureBatches $pages;
    private InMemoryMediaSlotRecord $record;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-media-pages-' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/child.php', <<<'PHP'
            <?php
            file_put_contents(__DIR__ . '/launches', json_encode([$argv[1], $argv[2], getenv('BAANDER_NATIVE_CLIENT_ID')]) . "\n", FILE_APPEND | LOCK_EX);
            $deadline = microtime(true) + 10;
            while (!is_file(__DIR__ . '/release-' . $argv[2]) && microtime(true) < $deadline) {
                usleep(10000);
            }
            PHP);
        $this->pages = new InMemoryPagePictureBatches();
        $this->record = new InMemoryMediaSlotRecord();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('deployments')]
    public function testAPageIsDrawnWhileEveryOtherSlotIsBusy(DeploymentProfile $profile, string $busySlot): void
    {
        $job = new TranscodeRuntimeSnapshot(Uuid::generate(), Uuid::generate(), 'request', new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 0, 0, 'pending', null, null);
        $runner = $this->runner($profile, [$job]);
        $batch = new PagePictureBatch(self::source(), 1600, 1, 8, 1);
        try {
            $runner->prepare();
            $this->stepUntil($runner, fn (): bool => count($this->launches()) === 1);
            $this->pages->admit($batch);
            $this->stepUntil($runner, fn (): bool => count($this->launches()) === 2);

            self::assertSame([
                ['video', $job->jobId->toString(), $busySlot],
                ['page', $batch->key(), 'media-page-0'],
            ], $this->launches());
            self::assertContains(['page', $batch->key(), null, 'media-page-0', 1], $this->record->write(count($this->record->writes) - 1));
        } finally {
            $runner->drain();
        }
    }

    /** @return iterable<string, array{DeploymentProfile, string}> */
    public static function deployments(): iterable
    {
        yield 'transcode' => [new DeploymentProfile(videoEncoderSlots: 1, audioEncoderSlots: 0), 'media-video-0'];
        yield 'remux in the compact layout' => [new DeploymentProfile('remux', 1, 2, 1, sharedCopySlots: 1, workerLayout: 'compact'), 'media-copy-0'];
    }

    public function testADeploymentDrawsOneBatchAtATimeAndTheNextAsSoonAsTheSlotIsFree(): void
    {
        $batches = [
            new PagePictureBatch(self::source(), 1600, 1, 8, 1),
            new PagePictureBatch(self::source(), 1600, 9, 16, 9),
        ];
        array_walk($batches, $this->pages->admit(...));
        // The cadence is longer than the test, so only the free slot can start the second batch.
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: 0), [], pendingSeconds: 3600.0);
        try {
            $runner->prepare();
            $this->stepUntil($runner, fn (): bool => $this->launches() !== []);
            for ($pass = 0; $pass < 5; ++$pass) {
                $runner->step(static fn (): bool => false);
            }
            self::assertSame([$batches[0]->key()], array_column($this->launches(), 1));

            $this->pages->finish($batches[0]);
            touch($this->directory . '/release-' . $batches[0]->key());
            $this->stepUntil($runner, fn (): bool => count($this->launches()) === 2);

            self::assertSame([$batches[0]->key(), $batches[1]->key()], array_column($this->launches(), 1));
        } finally {
            $runner->drain();
        }
    }

    public function testAbandonedBatchesAndRenditionsAreRemovedAtMostOnceAMinute(): void
    {
        $audio = $this->createMock(AudioRenditionRuntimePort::class);
        $audio->expects(self::once())->method('removeAbandoned');
        $runner = $this->runner(new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: 0), [], pendingSeconds: 0.0, audio: $audio);
        $runner->prepare();

        for ($pass = 0; $pass < 5; ++$pass) {
            $runner->step(static fn (): bool => false);
        }

        self::assertSame(1, $this->pages->cleanups);
    }

    private static function source(): PagePictureSource
    {
        return new PagePictureSource('/media/a.pdf', '0123456789abcdef', 1000, 1_798_500_000);
    }

    /** @param list<TranscodeRuntimeSnapshot> $videos */
    private function runner(DeploymentProfile $profile, array $videos, float $pendingSeconds = 0.05, ?AudioRenditionRuntimePort $audio = null): MediaWorkerRunner
    {
        $video = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $video->method('pending')->willReturn($videos);

        return new MediaWorkerRunner(
            $video,
            $audio ?? $this->createStub(AudioRenditionRuntimePort::class),
            $this->createStub(DiscMenuSessionStoreInterface::class),
            $this->createStub(DownloadWorkSourceInterface::class),
            $this->pages,
            $this->createStub(MediaWorkerAuthorityInterface::class),
            $this->record,
            $profile,
            $this->directory . '/child.php',
            pendingCadenceSeconds: $pendingSeconds,
        );
    }

    /** @param Closure(): bool $done */
    private function stepUntil(MediaWorkerRunner $runner, Closure $done): void
    {
        $deadline = microtime(true) + 5;
        while (!$done()) {
            self::assertLessThan($deadline, microtime(true), 'The runner did not get there.');
            $runner->step(static fn (): bool => false);
            usleep(10_000);
        }
    }

    /** @return list<array{string, string, string}> */
    private function launches(): array
    {
        $file = $this->directory . '/launches';

        return array_map(
            static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) ?: [] : [],
        );
    }
}

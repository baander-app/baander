<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\Port\Pdf\PdfOutcome;
use App\Transcode\Infrastructure\PagePicture\PagePictureExecutor;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class PagePictureExecutorTest extends TestCase
{
    private string $storage;
    private PagePictureFiles $files;
    private InMemoryPagePictureBatches $batches;
    private ScriptedPdfDocuments $documents;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-page-executor-' . bin2hex(random_bytes(8));
        mkdir($this->storage);
        touch($this->storage . '/a.pdf');
        $this->files = new PagePictureFiles(self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]), $this->storage);
        $this->batches = new InMemoryPagePictureBatches();
        $this->documents = new ScriptedPdfDocuments();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->storage);
    }

    public function testTheRequestedPageComesFirstThenTheRestThenThePagesBefore(): void
    {
        $this->execute($this->claim(12));

        self::assertSame([[12, 16], [9, 11]], $this->documents->runs);
        self::assertSame(range(9, 16), $this->drawn());
        self::assertSame([], $this->batches->works, 'The files speak for a batch that is drawn.');
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    public function testABatchThatNobodyWaitsForIsDrawnInOrder(): void
    {
        $this->execute($this->claim(null));

        self::assertSame([[9, 16]], $this->documents->runs);
    }

    public function testPagesThatAreThereAreNotDrawnAgain(): void
    {
        $this->documents->endings = [13 => PdfOutcome::Damaged];
        $this->execute($this->claim(12));
        $this->documents->endings = [];
        $this->documents->runs = [];

        $this->execute($this->claim(14));

        self::assertSame([[14, 16], [9, 11], [13, 13]], [$this->documents->runs[0], $this->documents->runs[1], $this->documents->runs[2]]);
        self::assertSame(range(9, 16), $this->drawn());
    }

    public function testARunThatEndsAtALimitIsFollowedByOneAfterThePagesItFinished(): void
    {
        $this->documents->pagesPerRun = 3;

        $this->execute($this->claim(9));

        self::assertSame([[9, 16], [12, 16], [15, 16]], $this->documents->runs);
        self::assertSame([], $this->batches->works);
    }

    public function testAPageThatCannotBeDrawnFailsTheBatchWithItsReasonAndKeepsTheOthers(): void
    {
        $this->documents->endings = [11 => PdfOutcome::LimitReached];

        $this->execute($this->claim(9));

        self::assertSame([9, 10], $this->drawn());
        $work = $this->batches->works['0123456789abcdef-1600-9'];
        self::assertTrue($work->failed);
        self::assertSame(PdfOutcome::LimitReached, $work->outcome);
        self::assertSame([[9, 16], [11, 16]], $this->documents->runs, 'The page is tried once more on its own time, and then no more.');
    }

    public function testAStopPutsTheBatchBackAndKeepsThePagesItFinished(): void
    {
        $this->execute($this->claim(9), fn (): bool => $this->files->holds(self::batch(null), 10));

        self::assertSame([9, 10], $this->drawn());
        self::assertFalse($this->batches->works['0123456789abcdef-1600-9']->failed);
        self::assertSame([], $this->batches->claims);
    }

    public function testAJobThatLostItsClaimStopsAndLeavesTheRowToTheNextOwner(): void
    {
        $claim = $this->claim(9);
        $this->batches->claims['0123456789abcdef-1600-9'] = 'another worker';

        $this->execute($claim);

        self::assertNotContains(16, $this->drawn());
        self::assertSame('another worker', $this->batches->claims['0123456789abcdef-1600-9']);
    }

    public function testAMissingFileAndAProgramThatCannotRunFailTheBatchWithoutAReasonFromThePdf(): void
    {
        unlink($this->storage . '/a.pdf');
        $this->execute($this->claim(9));
        self::assertTrue($this->batches->works['0123456789abcdef-1600-9']->failed);
        self::assertNull($this->batches->works['0123456789abcdef-1600-9']->outcome);

        $this->batches->works = [];
        touch($this->storage . '/a.pdf');
        $this->documents->error = new RuntimeException('no space left');
        $this->execute($this->claim(9));
        self::assertTrue($this->batches->works['0123456789abcdef-1600-9']->failed);
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    public function testACommandThatMayStillRunEndsTheChildWithAnError(): void
    {
        $this->documents->error = new NativeExecutionException('No answer.');

        $this->expectException(NativeExecutionException::class);
        $this->execute($this->claim(9));
    }

    public function testABatchThatPassesTheLimitOfTheCacheEvictsOlderPages(): void
    {
        $this->documents->bytes = 200 * 1024 ** 2;

        $this->execute($this->claim(9));

        // Eight sparse pages hold 1.6 GB, and 90 percent of the limit of 1 GiB leave room for four.
        self::assertCount(4, $this->drawn());
    }

    /** @param (Closure(): bool)|null $stopRequested */
    private function execute(PagePictureClaim $claim, ?Closure $stopRequested = null): void
    {
        new PagePictureExecutor($this->batches, $this->files, $this->documents, new NullLogger())->run($claim, $stopRequested ?? static fn (): bool => false);
    }

    private function claim(?int $requested): PagePictureClaim
    {
        $batch = self::batch($requested, $this->storage . '/a.pdf');
        $failed = $this->batches->works[$batch->key()] ?? null;
        if ($failed !== null) {
            $this->batches->reopen($failed, $batch);
        }
        $this->batches->admit($batch);
        $claim = $this->batches->claim($batch->key(), new MediaWorkerIdentity('baander.app:test', str_repeat('a', 32), 'media', 1));
        self::assertNotNull($claim);

        return $claim;
    }

    private static function batch(?int $requested, string $path = '/media/a.pdf'): PagePictureBatch
    {
        return new PagePictureBatch($path, '0123456789abcdef', 1600, 9, 16, $requested);
    }

    /** @return list<int> */
    private function drawn(): array
    {
        return array_filter(range(9, 16), fn (int $page): bool => $this->files->holds(self::batch(null), $page)) |> array_values(...);
    }
}

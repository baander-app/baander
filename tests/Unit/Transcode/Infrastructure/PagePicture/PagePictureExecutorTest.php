<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Infrastructure\PagePicture\PagePictureExecutor;
use App\Transcode\Infrastructure\PagePicture\PageWordsFile;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class PagePictureExecutorTest extends TestCase
{
    private const int MODIFIED_AT = 1_798_500_000;

    private string $storage;
    private PagePictureFiles $files;
    private InMemoryPagePictureBatches $batches;
    private ScriptedPdfDocuments $documents;
    private ScriptedComicArchives $comics;
    private ScriptedBookPreparation $books;
    private PreparedBookFiles $preparedBooks;

    protected function setUp(): void
    {
        $this->storage = sys_get_temp_dir() . '/baander-page-executor-' . bin2hex(random_bytes(8));
        mkdir($this->storage);
        $this->writeScannedFile();
        $settings = self::createConfiguredStub(SystemSettingsPortInterface::class, ['get' => 1]);
        $this->files = new PagePictureFiles($settings, $this->storage);
        $this->preparedBooks = new PreparedBookFiles($settings, $this->storage);
        $this->batches = new InMemoryPagePictureBatches();
        $this->documents = new ScriptedPdfDocuments();
        $this->comics = new ScriptedComicArchives();
        $this->books = new ScriptedBookPreparation();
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
        $this->documents->endings = [13 => DocumentOutcome::Damaged];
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
        $this->documents->endings = [11 => DocumentOutcome::LimitReached];

        $this->execute($this->claim(9));

        self::assertSame([9, 10], $this->drawn());
        $work = $this->batches->works['0123456789abcdef-1600-9'];
        self::assertTrue($work->failed);
        self::assertSame(DocumentOutcome::LimitReached, $work->outcome);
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
        $this->writeScannedFile();
        $this->documents->error = new RuntimeException('no space left');
        $this->execute($this->claim(9));
        self::assertTrue($this->batches->works['0123456789abcdef-1600-9']->failed);
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    /** @param Closure(string): void $change */
    #[DataProvider('changes')]
    public function testAFileThatChangedSinceTheScanIsNotDrawn(Closure $change): void
    {
        $change($this->storage . '/a.pdf');

        $this->execute($this->claim(9));

        self::assertSame([], $this->documents->runs);
        self::assertFailedWithoutAReasonFromThePdf($this->batches->works);
    }

    /** @param Closure(string): void $change */
    #[DataProvider('changes')]
    public function testPagesOfAFileThatChangedDuringARunAreNotPublished(Closure $change): void
    {
        $claim = $this->claim(9);
        $this->documents->beforePage[11] = fn () => $change($this->storage . '/a.pdf');

        $this->execute($claim);

        self::assertSame([9, 10], $this->drawn(), 'The pages before were drawn from the scanned file.');
        self::assertFailedWithoutAReasonFromThePdf($this->batches->works);
    }

    /** @return iterable<string, array{Closure(string): void}> */
    public static function changes(): iterable
    {
        yield 'another size' => [static function (string $file): void {
            file_put_contents($file, '%PDF of another issue');
            touch($file, self::MODIFIED_AT);
        }];
        yield 'another time' => [static function (string $file): void {
            file_put_contents($file, '%PDX');
            touch($file, self::MODIFIED_AT + 1);
        }];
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

    public function testWordsAreReadForTheRequestedPageFirstAndThenForAllOthersAtOnce(): void
    {
        $this->documents->empty = [11];

        $this->execute($this->claim(12, words: true));

        self::assertSame([[12, 12], [1, 11], [13, 50]], $this->documents->runs);
        self::assertSame([], $this->batches->works);
        self::assertSame('side 12', PageWordsFile::read((string) $this->files->read(self::words(), 12))[0]['text'] ?? null);
        self::assertSame([], PageWordsFile::read((string) $this->files->read(self::words(), 11)), 'A page without words is read, too.');
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    public function testAPageWhoseWordsCannotBeReadLeavesTheRequestedOneItsWords(): void
    {
        $this->documents->endings = [40 => DocumentOutcome::LimitReached];

        $this->execute($this->claim(12, words: true));

        self::assertTrue($this->files->holds(self::words(), 12));
        self::assertFalse($this->files->holds(self::words(), 13));
        self::assertSame(DocumentOutcome::LimitReached, $this->batches->works['0123456789abcdef-words-1']->outcome);
    }

    public function testWordsOfAFileThatChangedDuringARunAreNotPublished(): void
    {
        $this->documents->beforePage[30] = function (): void {
            file_put_contents($this->storage . '/a.pdf', '%PDF of another issue');
        };

        $this->execute($this->claim(12, words: true));

        self::assertFalse($this->files->holds(self::words(), 13));
        self::assertTrue($this->batches->works['0123456789abcdef-words-1']->failed);
    }

    public function testABrokenPageOfAComicLeavesThePagesOnBothSidesTheirs(): void
    {
        $this->makeComic();
        $this->comics->broken = [12];

        $this->execute($this->claim(12));

        self::assertSame([[12, 13, 14, 15, 16, 9, 10, 11]], $this->comics->runs);
        self::assertSame([9, 10, 11, 13, 14, 15, 16], $this->drawn());
        self::assertSame(DocumentOutcome::Damaged, $this->batches->works['0123456789abcdef-1600-9']->outcome);
        self::assertSame([], $this->documents->runs, 'No PDF program sees the archive.');

        $this->comics->broken = [];
        $this->execute($this->claim(12));

        self::assertSame([12], $this->comics->runs[1]);
        self::assertSame(range(9, 16), $this->drawn());
        self::assertSame([], $this->batches->works);
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    public function testAStopPutsTheBatchOfAComicBack(): void
    {
        $this->makeComic();

        $this->execute($this->claim(9), fn (): bool => $this->files->holds(self::batch(null), 10));

        self::assertSame([9, 10], $this->drawn());
        self::assertFalse($this->batches->works['0123456789abcdef-1600-9']->failed);
    }

    public function testAComicHasNoWordsToRead(): void
    {
        $this->makeComic();

        $this->execute($this->claim(12, words: true));

        self::assertSame([[], []], [$this->comics->runs, $this->documents->runs]);
        self::assertTrue($this->batches->works['0123456789abcdef-words-1']->failed);
    }

    public function testABookIsPreparedOnceAndMovedIntoPlaceAsAWhole(): void
    {
        $batch = $this->book();

        $this->execute($this->claimOf($batch));
        $this->execute($this->claimOf($batch));

        self::assertSame([$batch->source->path], $this->books->runs, 'A book that is there is not prepared again.');
        self::assertSame([[], []], [$this->comics->runs, $this->documents->runs], 'A book is a ZIP archive and no comic.');
        self::assertStringEqualsFile($this->preparedBooks->read($batch->source) . '/1.xhtml', 'section');
        self::assertSame([], $this->batches->works);
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    public function testABookThatCannotBePreparedFailsWithItsReasonAndLeavesNothing(): void
    {
        $this->books->outcome = DocumentOutcome::Encrypted;
        $batch = $this->book();

        $this->execute($this->claimOf($batch));

        self::assertSame([true, DocumentOutcome::Encrypted], [$this->batches->works[$batch->key()]->failed, $this->batches->works[$batch->key()]->outcome]);
        self::assertNull($this->preparedBooks->read($batch->source));
    }

    public function testABookWhoseFileChangesWhileItIsPreparedIsNotKept(): void
    {
        $batch = $this->book();
        $this->books->meanwhile = static fn (): bool => touch($batch->source->path, self::MODIFIED_AT + 60);

        $this->execute($this->claimOf($batch));

        self::assertSame([true, null], [$this->batches->works[$batch->key()]->failed, $this->batches->works[$batch->key()]->outcome]);
        self::assertNull($this->preparedBooks->read($batch->source));
    }

    public function testAStopPutsABookBackIntoTheQueue(): void
    {
        $batch = $this->book();

        $this->execute($this->claimOf($batch), static fn (): bool => true);

        self::assertFalse($this->batches->works[$batch->key()]->failed);
        self::assertNull($this->preparedBooks->read($batch->source));
    }

    private function book(): PagePictureBatch
    {
        $this->makeComic();

        return PagePictureBatch::ofBook(new DocumentSource($this->storage . '/a.pdf', '0123456789abcdef', strlen('%PDF'), self::MODIFIED_AT));
    }

    /** As long as the PDF, since the size is part of what the scan found. */
    private function makeComic(): void
    {
        file_put_contents($this->storage . '/a.pdf', "PK\x03\x04");
        touch($this->storage . '/a.pdf', self::MODIFIED_AT);
    }

    /** @param (Closure(): bool)|null $stopRequested */
    private function execute(PagePictureClaim $claim, ?Closure $stopRequested = null): void
    {
        new PagePictureExecutor($this->batches, $this->files, $this->documents, $this->comics, $this->books, $this->preparedBooks, new NullLogger())
            ->run($claim, $stopRequested ?? static fn (): bool => false);
    }

    private function claim(?int $requested, bool $words = false): PagePictureClaim
    {
        return $this->claimOf($words ? self::words($requested, $this->storage . '/a.pdf') : self::batch($requested, $this->storage . '/a.pdf'));
    }

    private function claimOf(PagePictureBatch $batch): PagePictureClaim
    {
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
        return new PagePictureBatch(new DocumentSource($path, '0123456789abcdef', strlen('%PDF'), self::MODIFIED_AT), 1600, 9, 16, $requested);
    }

    private static function words(?int $requested = null, string $path = '/media/a.pdf'): PagePictureBatch
    {
        return new PagePictureBatch(new DocumentSource($path, '0123456789abcdef', strlen('%PDF'), self::MODIFIED_AT), null, 1, 50, $requested);
    }

    private function writeScannedFile(): void
    {
        file_put_contents($this->storage . '/a.pdf', '%PDF');
        touch($this->storage . '/a.pdf', self::MODIFIED_AT);
    }

    /** @param array<string, PagePictureWork> $works */
    private static function assertFailedWithoutAReasonFromThePdf(array $works): void
    {
        self::assertSame([true, null], [$works['0123456789abcdef-1600-9']->failed, $works['0123456789abcdef-1600-9']->outcome]);
    }

    /** @return list<int> */
    private function drawn(): array
    {
        return array_filter(range(9, 16), fn (int $page): bool => $this->files->holds(self::batch(null), $page)) |> array_values(...);
    }
}

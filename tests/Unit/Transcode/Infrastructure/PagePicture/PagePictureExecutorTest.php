<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\DTO\PagePictureRequest;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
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
        $this->execute($this->claim(9), fn (): bool => $this->files->holds(self::batch(), 10));

        self::assertSame([9, 10], $this->drawn());
        self::assertFalse($this->batches->works['0123456789abcdef-1600-9']->failed);
        self::assertSame([], $this->batches->claims);
    }

    public function testABatchGivesWayOnceItsReaderHasThePageAndAnotherReaderWaitsElsewhere(): void
    {
        $claim = $this->claim(9);
        $this->documents->beforePage[10] = $this->readerWaitsElsewhere(...);

        $this->execute($claim);

        self::assertSame([[9, 16]], $this->documents->runs);
        self::assertSame([9, 10], $this->drawn(), 'The finished pages stay.');
        self::assertFalse($this->batches->works['0123456789abcdef-1600-9']->failed);
        self::assertSame([], $this->batches->claims, 'The batch is queued again.');

        $this->batches->finish(self::batch(first: 57));
        $this->execute($this->claim(null));

        self::assertSame([[11, 16]], array_slice($this->documents->runs, 1));
        self::assertSame(range(9, 16), $this->drawn());
    }

    public function testABatchThatNobodyWaitsForGivesWayBeforeItsFirstPage(): void
    {
        $this->readerWaitsElsewhere();

        $this->execute($this->claim(null));

        self::assertSame([], $this->documents->runs);
        self::assertArrayHasKey('0123456789abcdef-1600-9', $this->batches->works);
        self::assertSame([], $this->batches->claims);
    }

    public function testABatchGivesWayInTheMiddleOfAPageThatNobodyWaitsFor(): void
    {
        $claim = $this->claim(9);
        $this->documents->secondsPerPage[10] = 5.0;
        $this->documents->beforePage[10] = $this->readerWaitsElsewhere(...);
        $startedAt = microtime(true);

        $this->execute($claim);

        self::assertLessThan(2.0, microtime(true) - $startedAt);
        self::assertSame([9], $this->drawn());
        self::assertSame([], $this->batches->claims);
    }

    public function testOfTwoReadersOfTwoBatchesTheOneOfTheRunningBatchGetsThePageFirst(): void
    {
        $this->readerWaitsElsewhere();
        $this->documents->secondsPerPage[12] = 0.6;

        $this->execute($this->claim(12));

        self::assertSame([12], $this->drawn(), 'The other batch follows at once.');
        self::assertSame([], $this->batches->claims);
    }

    public function testAJumpWithinTheRunningBatchIsAnsweredBeforeThePagesBetween(): void
    {
        $claim = $this->claim(9);
        $this->documents->beforePage[10] = fn () => $this->readerWaits($claim->work->batch, 15);

        $this->execute($claim);

        self::assertSame([[9, 16], [15, 16], [11, 14]], $this->documents->runs);
        self::assertSame(range(9, 16), $this->drawn());
        self::assertSame([], $this->batches->works);
    }

    public function testAPageThatAReaderWaitsForIsFinishedBeforeThatOfAnotherReader(): void
    {
        $claim = $this->claim(10);
        $this->documents->secondsPerPage[10] = 0.6;
        $this->documents->beforePage[10] = fn () => $this->readerWaits($claim->work->batch, 14);

        $this->execute($claim);

        self::assertSame([[10, 16], [14, 16]], array_slice($this->documents->runs, 0, 2));
        self::assertSame(range(9, 16), $this->drawn());
    }

    public function testPagesThatReadersWaitForAreDrawnBeforeThePageBetweenThem(): void
    {
        $claim = $this->claim(12);
        $this->readerWaits($claim->work->batch, 14);

        $this->execute($claim);

        self::assertSame([[12, 12], [14, 16], [9, 11], [13, 13]], $this->documents->runs);
    }

    public function testABatchThatIsDrawnLeavesTheQueueAlthoughAReaderWaitsElsewhere(): void
    {
        $claim = $this->claim(9);
        $this->documents->beforePage[16] = $this->readerWaitsElsewhere(...);

        $this->execute($claim);

        self::assertSame(['0123456789abcdef-1600-57'], array_keys($this->batches->works));
    }

    public function testABatchThatGivesWayLeavesTheCleaningOfTheCacheToTheNextOne(): void
    {
        $claim = $this->claim(9);
        $this->documents->bytes = 200 * 1024 ** 2;
        $this->documents->beforePage[15] = $this->readerWaitsElsewhere(...);

        $this->execute($claim);

        self::assertSame(range(9, 15), $this->drawn());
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

    public function testSmallPicturesLeaveTheCleaningOfTheCacheToTheNextBatchOfPagesToRead(): void
    {
        $this->documents->bytes = 200 * 1024 ** 2;
        $small = PagePictureBatch::around(self::batch($this->storage . '/a.pdf')->source, 100, 1, PagePicturesInterface::OVERVIEW_WIDTH);
        $kept = fn (): int => array_filter(range(1, 24), fn (int $page): bool => $this->files->holds($small, $page)) |> count(...);

        $this->execute($this->claimOf($small));
        self::assertSame(24, $kept());

        $this->execute($this->claim(9));
        self::assertSame(4, $kept() + count($this->drawn()));
    }

    public function testWordsAreReadForTheRequestedPageFirstAndThenForAllOthersAtOnce(): void
    {
        $this->documents->empty = [11];

        $this->execute($this->claim(12, words: true));

        self::assertSame([[12, 12], [13, 50], [1, 11]], $this->documents->runs);
        self::assertSame([], $this->batches->works);
        self::assertSame('side 12', PageWordsFile::read((string) $this->files->read(self::words(), 12))[0]['text'] ?? null);
        self::assertSame([], PageWordsFile::read((string) $this->files->read(self::words(), 11)), 'A page without words is read, too.');
        self::assertDirectoryDoesNotExist($this->storage . '/page-pictures/scratch');
    }

    public function testWordsThatReadersWaitForAreReadBeforeAllOthers(): void
    {
        $claim = $this->claim(12, words: true);
        $this->readerWaits($claim->work->batch, 30);

        $this->execute($claim);

        self::assertSame([[12, 12], [30, 30], [31, 50], [1, 11], [13, 29]], $this->documents->runs);
    }

    public function testTheWordsOfOtherPagesGiveWayToAPageThatSomebodyWaitsFor(): void
    {
        $claim = $this->claim(12, words: true);
        $this->documents->beforePage[12] = $this->readerWaitsElsewhere(...);

        $this->execute($claim);

        self::assertSame([[12, 12]], $this->documents->runs);
        self::assertSame([], $this->batches->claims);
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

        $this->execute($this->claim(9), fn (): bool => $this->files->holds(self::batch(), 10));

        self::assertSame([9, 10], $this->drawn());
        self::assertFalse($this->batches->works['0123456789abcdef-1600-9']->failed);
    }

    public function testAJumpWithinTheRunningBatchOfAComicIsAnsweredBeforeThePagesBetween(): void
    {
        $this->makeComic();
        $claim = $this->claim(9);
        $this->comics->beforePage[10] = fn () => $this->readerWaits($claim->work->batch, 15);

        $this->execute($claim);

        self::assertSame([range(9, 16), [15, 16, 11, 12, 13, 14]], $this->comics->runs);
        self::assertSame([], $this->batches->works);
    }

    public function testTheBatchOfAComicGivesWay(): void
    {
        $this->makeComic();
        $claim = $this->claim(9);
        $this->comics->beforePage[10] = $this->readerWaitsElsewhere(...);

        $this->execute($claim);

        self::assertSame([9, 10], $this->drawn());
        self::assertSame([], $this->batches->claims);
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

    public function testABookIsFinishedAlthoughItsReaderLeftAndAnotherOneWaits(): void
    {
        $batch = $this->book();
        $this->books->meanwhile = $this->readerWaitsElsewhere(...);

        $this->execute($this->claimOf($batch));

        self::assertNotNull($this->preparedBooks->read($batch->source));
        self::assertArrayNotHasKey($batch->key(), $this->batches->works);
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

    /** @param int|null $requested the page that a reader waits for; the readers of an earlier claim have left */
    private function claim(?int $requested, bool $words = false): PagePictureClaim
    {
        $batch = $words ? self::words($this->storage . '/a.pdf') : self::batch($this->storage . '/a.pdf');
        unset($this->batches->waiting[$batch->key()]);
        if ($requested !== null) {
            $this->readerWaits($batch, $requested);
        }

        return $this->claimOf($batch);
    }

    /** Another reader, who does not leave before the test does. */
    private function readerWaits(PagePictureBatch $batch, int $page): void
    {
        $this->batches->join(new PagePictureRequest($batch, $page, 'reader of ' . $page));
    }

    /** A reader of the same file, whose page no claim draws yet. */
    private function readerWaitsElsewhere(): void
    {
        $this->readerWaits(self::batch($this->storage . '/a.pdf', 57), 61);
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

    private static function batch(string $path = '/media/a.pdf', int $first = 9): PagePictureBatch
    {
        return new PagePictureBatch(new DocumentSource($path, '0123456789abcdef', strlen('%PDF'), self::MODIFIED_AT), 1600, $first, $first + 7);
    }

    private static function words(string $path = '/media/a.pdf'): PagePictureBatch
    {
        return new PagePictureBatch(new DocumentSource($path, '0123456789abcdef', strlen('%PDF'), self::MODIFIED_AT), null, 1, 50);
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
        return array_filter(range(9, 16), fn (int $page): bool => $this->files->holds(self::batch(), $page)) |> array_values(...);
    }
}

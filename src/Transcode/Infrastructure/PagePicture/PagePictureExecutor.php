<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Shared\Domain\ValueObject\DocumentFormat;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureClaim;
use App\Transcode\Application\Port\BookPreparationInterface;
use App\Transcode\Application\Port\Document\ComicArchivePortInterface;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;
use App\Transcode\Infrastructure\Storage\WorkerOwnedTreeRemovalException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/** Draws one claimed batch or reads its words, and publishes each page as soon as it is finished, or prepares a book. */
#[AsAlias('worker.media.page_executor', public: true)]
final readonly class PagePictureExecutor
{
    public function __construct(
        private PagePictureBatchesInterface $batches,
        private PagePictureFiles $files,
        private PdfDocumentPortInterface $documents,
        private ComicArchivePortInterface $comics,
        private BookPreparationInterface $books,
        private PreparedBookFiles $preparedBooks,
        private LoggerInterface $logger,
    ) {
    }

    /** @param callable(): bool $stopRequested */
    public function run(PagePictureClaim $claim, callable $stopRequested): void
    {
        $batch = $claim->work->batch;
        $turn = new BatchTurn($this->batches, $this->files, $claim, $stopRequested(...));
        try {
            $outcome = $batch->isBook ? $this->prepareBook($batch, $turn) : $this->draw($batch, $turn);
            if ($outcome === null) {
                // The next job cleans the cache: somebody may wait for the slot.
                $this->batches->defer($claim);

                return;
            }
            $outcome === DocumentOutcome::Done
                ? $this->batches->complete($claim)
                : $this->fail($claim, $outcome, 'the program ended with ' . $outcome->value);
            // This lists the whole cache while the slot is held, and small pictures hardly fill it.
            if ($batch->width !== PagePicturesInterface::OVERVIEW_WIDTH) {
                $batch->isBook ? $this->preparedBooks->evict() : $this->files->evict();
            }
        } catch (Throwable $error) {
            // The daemon may still run the command, so only the end of the whole unit is safe.
            if ($error instanceof NativeExecutionException && $error->uncertain) {
                throw $error;
            }
            $this->fail($claim, null, $error->getMessage());
        } finally {
            try {
                $this->files->removeScratch();
            } catch (WorkerOwnedTreeRemovalException $stayed) {
                $this->logger->warning('The scratch folder of the page pictures stayed; the next batch removes it.', ['exception' => $stayed]);
            }
        }
    }

    /**
     * A run that ends early keeps the pages it finished, and the next one starts after them, so a slow server draws
     * a batch in as many runs as it needs. A reader who begins to wait for another page than the one in work ends
     * the run, too.
     *
     * @return DocumentOutcome|null null when the turn of the batch ended before its last page
     */
    private function draw(PagePictureBatch $batch, BatchTurn $turn): ?DocumentOutcome
    {
        $isComic = self::isComic($batch->source);
        while (($pages = $turn->pages()) !== []) {
            $turn->assertFileUnchanged();
            $scratch = $this->files->scratch($batch->key());
            $outcome = match (true) {
                // Each page is a picture of its own, so one that cannot be drawn leaves the others theirs.
                $isComic => $this->comics->draw($batch->source->path, $pages, $batch->width ?? throw new RuntimeException('a comic has no words'), $scratch, $turn->follow(...)),
                $batch->width === null => $this->readWords($batch, $pages, $scratch, $turn),
                default => $this->documents->draw($batch->source->path, $pages[0], self::endOfRun($pages), $batch->width, $scratch, $turn->follow(...)),
            };
            if ($outcome !== null && (!$this->files->holds($batch, $pages[0]) || ($isComic && $outcome !== DocumentOutcome::Done))) {
                return $outcome === DocumentOutcome::Done ? DocumentOutcome::Damaged : $outcome;
            }
        }

        return $turn->isOver() ? null : DocumentOutcome::Done;
    }

    /**
     * Words are ready only at the end of a run, so a page that a reader waits for has a run of its own, which also
     * keeps it apart from a page that no program can read.
     *
     * @param non-empty-list<int> $pages
     */
    private function readWords(PagePictureBatch $batch, array $pages, string $scratch, BatchTurn $turn): ?DocumentOutcome
    {
        return $this->documents->words(
            $batch->source->path,
            $pages[0],
            $turn->isAwaited($pages[0]) ? $pages[0] : self::endOfRun($pages),
            $scratch,
            $turn->follow(...),
            static function (int $page, array $words) use ($scratch, $turn): void {
                PageWordsFile::write($scratch . '/' . $page, $words);
                $turn->publish([$page => $scratch . '/' . $page]);
                $turn->holdsClaim();
            },
        );
    }

    private function prepareBook(PagePictureBatch $batch, BatchTurn $turn): ?DocumentOutcome
    {
        if ($this->preparedBooks->read($batch->source) !== null) {
            return DocumentOutcome::Done;
        }
        $turn->assertFileUnchanged();
        $scratch = $this->files->scratch($batch->key());
        $outcome = $this->books->prepare($batch->source->path, $scratch, $turn->holdsClaim(...));
        if ($outcome === DocumentOutcome::Done) {
            $turn->assertFileUnchanged();
            $this->preparedBooks->publish($batch->source, $scratch . '/' . BookPreparationInterface::PREPARED);
        }

        return $outcome;
    }

    /**
     * The last of the pages that follow one another from the first on, which one run of a program can draw.
     *
     * @param non-empty-list<int> $pages
     */
    private static function endOfRun(array $pages): int
    {
        $last = $pages[0];
        foreach (array_slice($pages, 1) as $page) {
            if ($page !== $last + 1) {
                break;
            }
            $last = $page;
        }

        return $last;
    }

    private static function isComic(DocumentSource $source): bool
    {
        return DocumentFormat::ofHead((string) @file_get_contents($source->path, length: DocumentFormat::HEAD_BYTES)) === DocumentFormat::Archive;
    }

    private function fail(PagePictureClaim $claim, ?DocumentOutcome $outcome, string $reason): void
    {
        $this->batches->fail($claim, $outcome);
        $this->logger->warning('The page job {batch} failed: {reason}', ['batch' => $claim->work->batch->key(), 'reason' => $reason]);
    }
}

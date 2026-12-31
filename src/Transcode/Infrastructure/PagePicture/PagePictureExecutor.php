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
use App\Transcode\Application\Port\Document\PdfDocumentPortInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;
use App\Transcode\Infrastructure\Storage\WorkerOwnedTreeRemovalException;
use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/** Draws one claimed batch or reads its words, and publishes each page as soon as it is finished, or prepares a book. */
#[AsAlias('worker.media.page_executor', public: true)]
final readonly class PagePictureExecutor
{
    private const int RENEW_NANOSECONDS = 1_000_000_000;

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
        try {
            $outcome = $this->draw($claim, $stopRequested);
            match ($outcome) {
                null => $this->batches->defer($claim),
                DocumentOutcome::Done => $this->batches->complete($claim),
                default => $this->fail($claim, $outcome, 'the program ended with ' . $outcome->value),
            };
            $claim->work->batch->isBook ? $this->preparedBooks->evict() : $this->files->evict();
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
     * From the page that a reader waits for to the end of the batch, then the pages before it. A run
     * that ends early keeps the pages it finished, and the next one starts after them, so a slow server
     * draws a batch in as many runs as it needs. Words are ready only at the end of a run, so the page
     * that a reader waits for has a run of its own, which also keeps it apart from a page that no program
     * can read.
     *
     * @param callable(): bool $stopRequested
     *
     * @return DocumentOutcome|null null when the drawing was stopped
     */
    private function draw(PagePictureClaim $claim, callable $stopRequested): ?DocumentOutcome
    {
        $batch = $claim->work->batch;
        $start = $batch->requestedPage ?? $batch->firstPage;
        $publish = $this->publisher($claim, $stopRequested);
        if ($batch->isBook) {
            return $this->prepareBook($batch, $publish);
        }
        if (self::isComic($batch->source)) {
            return $this->drawComic($batch, $start, $publish);
        }
        $runs = $batch->width === null
            ? [[$start, $start], [$batch->firstPage, $batch->lastPage]]
            : [[$start, $batch->lastPage], [$batch->firstPage, $start - 1]];
        foreach ($runs as [$first, $last]) {
            while (($missing = $this->missing($batch, $first, $last)) !== []) {
                self::assertUnchanged($batch->source);
                $scratch = $this->files->scratch($batch->key());
                $outcome = $batch->width === null
                    ? $this->documents->words(
                        $batch->source->path,
                        $missing[0],
                        array_last($missing),
                        $scratch,
                        static fn (): bool => $publish([]),
                        static function (int $page, array $words) use ($scratch, $publish): void {
                            PageWordsFile::write($scratch . '/' . $page, $words);
                            $publish([$page => $scratch . '/' . $page]);
                        },
                    )
                    : $this->documents->draw($batch->source->path, $missing[0], array_last($missing), $batch->width, $scratch, $publish);
                if ($outcome === null) {
                    return null;
                }
                if (!$this->files->holds($batch, $missing[0])) {
                    return $outcome === DocumentOutcome::Done ? DocumentOutcome::Damaged : $outcome;
                }
            }
        }

        return DocumentOutcome::Done;
    }

    /**
     * All pages at once, in the order of the runs above: each is a picture of its own, so one that cannot be
     * drawn leaves the others theirs.
     *
     * @param Closure(array<int, string>): bool $publish
     */
    private function drawComic(PagePictureBatch $batch, int $start, Closure $publish): ?DocumentOutcome
    {
        if ($batch->width === null) {
            throw new RuntimeException('a comic has no words');
        }
        $order = [...range($start, $batch->lastPage), ...($start > $batch->firstPage ? range($batch->firstPage, $start - 1) : [])];
        $missing = array_values(array_filter($order, fn (int $page): bool => !$this->files->holds($batch, $page)));
        if ($missing === []) {
            return DocumentOutcome::Done;
        }
        self::assertUnchanged($batch->source);

        return $this->comics->draw($batch->source->path, $missing, $batch->width, $this->files->scratch($batch->key()), $publish);
    }

    /** @param Closure(array<int, string>): bool $publish */
    private function prepareBook(PagePictureBatch $batch, Closure $publish): ?DocumentOutcome
    {
        if ($this->preparedBooks->read($batch->source) !== null) {
            return DocumentOutcome::Done;
        }
        self::assertUnchanged($batch->source);
        $scratch = $this->files->scratch($batch->key());
        $outcome = $this->books->prepare($batch->source->path, $scratch, static fn (): bool => $publish([]));
        if ($outcome === DocumentOutcome::Done) {
            self::assertUnchanged($batch->source);
            $this->preparedBooks->publish($batch->source, $scratch . '/' . BookPreparationInterface::PREPARED);
        }

        return $outcome;
    }

    private static function isComic(DocumentSource $source): bool
    {
        return DocumentFormat::ofHead((string) @file_get_contents($source->path, length: DocumentFormat::HEAD_BYTES)) === DocumentFormat::Archive;
    }

    /**
     * The next pages without a picture that follow one another.
     *
     * @return list<int>
     */
    private function missing(PagePictureBatch $batch, int $first, int $last): array
    {
        $missing = [];
        for ($page = $first; $page <= $last; ++$page) {
            if (!$this->files->holds($batch, $page)) {
                $missing[] = $page;
            } elseif ($missing !== []) {
                break;
            }
        }

        return $missing;
    }

    /**
     * @param callable(): bool $stopRequested
     *
     * @return Closure(array<int, string>): bool
     */
    private function publisher(PagePictureClaim $claim, callable $stopRequested): Closure
    {
        $renewAt = 0;

        return function (array $pictures) use ($claim, $stopRequested, &$renewAt): bool {
            if ($pictures !== []) {
                self::assertUnchanged($claim->work->batch->source);
            }
            foreach ($pictures as $page => $file) {
                $this->files->publish($claim->work->batch, $page, $file);
            }
            if ($stopRequested()) {
                return false;
            }
            if (hrtime(true) >= $renewAt) {
                $renewAt = hrtime(true) + self::RENEW_NANOSECONDS;

                return $this->batches->renew($claim);
            }

            return true;
        };
    }

    /** The pictures get the name of the scanned content, so another content must not be drawn under it. */
    private static function assertUnchanged(DocumentSource $source): void
    {
        clearstatcache(true, $source->path);
        $file = @stat($source->path);
        if ($file === false || $file['size'] !== $source->size || $file['mtime'] !== $source->modifiedAt) {
            throw new RuntimeException('the file is gone or changed since the last scan');
        }
    }

    private function fail(PagePictureClaim $claim, ?DocumentOutcome $outcome, string $reason): void
    {
        $this->batches->fail($claim, $outcome);
        $this->logger->warning('The page job {batch} failed: {reason}', ['batch' => $claim->work->batch->key(), 'reason' => $reason]);
    }
}

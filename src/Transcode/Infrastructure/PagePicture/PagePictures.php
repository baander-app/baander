<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Shared\Infrastructure\Swoole\Async;
use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\DTO\PagePictureWork;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\PagePictureSource;
use App\Transcode\Application\Port\Document\PageWordsInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** The web server's side of the page pictures and words: it queues batches for the media worker and waits for its files. */
#[AsAlias(PagePicturesInterface::class)]
#[AsAlias(PageWordsInterface::class)]
final readonly class PagePictures implements PagePicturesInterface, PageWordsInterface
{
    private const float POLL_SECONDS = 0.05;

    /** A reader within this many pages of a batch's end needs the next batch soon. */
    private const int LAST_PAGES = 2;

    /** @param float $lookSeconds between two looks of a waiting request at the queue; the file is looked for more often */
    public function __construct(
        private PagePictureFiles $files,
        private PagePictureBatchesInterface $batches,
        private PooledDatabase $database,
        private float $waitSeconds = 20.0,
        private float $lookSeconds = 1.0,
    ) {
    }

    #[\Override]
    public function page(PagePictureSource $source, int $pageCount, int $page, int $width): string
    {
        return $this->result($source, $pageCount, $page, $width);
    }

    #[\Override]
    public function words(PagePictureSource $source, int $pageCount, int $page): array
    {
        $file = $this->result($source, $pageCount, $page, null);

        // Null when the file left the cache since; the next request has it made again.
        return PageWordsFile::read($file) ?? throw new PagePictureBusyException();
    }

    private function result(PagePictureSource $source, int $pageCount, int $page, ?int $width): string
    {
        if ($page < 1 || $page > $pageCount) {
            throw new InvalidArgumentException('The file has no such page.');
        }
        $batch = PagePictureBatch::around($source, $pageCount, $page, $width);
        $picture = $this->files->read($batch, $page);
        if ($picture === null) {
            $this->batches->admit($batch);
        }
        if ($page > $batch->lastPage - self::LAST_PAGES) {
            $this->prepare($batch->following($pageCount));
        }

        return $picture ?? $this->await($batch, $page);
    }

    private function prepare(?PagePictureBatch $batch): void
    {
        if ($batch !== null && !array_all(range($batch->firstPage, $batch->lastPage), fn (int $page): bool => $this->files->holds($batch, $page))) {
            $this->batches->admit($batch);
        }
    }

    /**
     * A failure that was there before this reader is tried again; one that comes while the reader
     * waits ends the wait, so that a reader waits for one attempt at most. Between two looks at the
     * queue the request holds no connection, so waiting readers cannot use up the web worker's few.
     */
    private function await(PagePictureBatch $batch, int $page): string
    {
        $deadline = hrtime(true) + (int) ($this->waitSeconds * 1e9);
        $lookAt = 0;
        $isFirstLook = true;
        do {
            $looks = hrtime(true) >= $lookAt;
            // The picture is looked for after the row, because a job publishes its pictures before it ends its row.
            $work = $looks ? $this->batches->watch($batch->key()) : null;
            $picture = $this->files->read($batch, $page);
            if ($picture !== null) {
                return $picture;
            }
            if ($looks) {
                $this->keepQueued($batch, $work, $isFirstLook);
                $this->database->release();
                $lookAt = hrtime(true) + (int) ($this->lookSeconds * 1e9);
                $isFirstLook = false;
            }
            Async::sleep(self::POLL_SECONDS);
        } while (hrtime(true) < $deadline);

        throw new PagePictureBusyException();
    }

    private function keepQueued(PagePictureBatch $batch, ?PagePictureWork $work, bool $isFirstLook): void
    {
        if ($work === null) {
            // The batch was drawn, and the picture left the cache since.
            $this->batches->admit($batch);
        } elseif ($work->failed && $isFirstLook) {
            $this->batches->reopen($work, $batch);
        } elseif ($work->failed) {
            throw new PagePictureFailedException($work->outcome);
        }
    }
}

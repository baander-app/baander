<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePicturesInterface;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PageWordsInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\Storage\PagePictureFiles;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** The web server's side of the page pictures and words: it queues batches for the media worker and waits for its files. */
#[AsAlias(PagePicturesInterface::class)]
#[AsAlias(PageWordsInterface::class)]
final readonly class PagePictures implements PagePicturesInterface, PageWordsInterface
{
    /** A reader within this many pages of a batch's end needs the next batch soon. */
    private const int LAST_PAGES = 2;

    public function __construct(
        private PagePictureFiles $files,
        private PagePictureBatchesInterface $batches,
        private BatchWait $wait,
    ) {
    }

    #[\Override]
    public function page(DocumentSource $source, int $pageCount, int $page, int $width): string
    {
        return $this->result($source, $pageCount, $page, $width);
    }

    #[\Override]
    public function words(DocumentSource $source, int $pageCount, int $page): array
    {
        $file = $this->result($source, $pageCount, $page, null);

        // Null when the file left the cache since; the next request has it made again.
        return PageWordsFile::read($file) ?? throw new PagePictureBusyException();
    }

    private function result(DocumentSource $source, int $pageCount, int $page, ?int $width): string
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

        return $picture ?? $this->wait->for($batch, fn (): ?string => $this->files->read($batch, $page));
    }

    private function prepare(?PagePictureBatch $batch): void
    {
        if ($batch !== null && !array_all(range($batch->firstPage, $batch->lastPage), fn (int $page): bool => $this->files->holds($batch, $page))) {
            $this->batches->admit($batch);
        }
    }
}

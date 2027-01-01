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

    /** As many batches of small pictures are queued at once, which are 240 pages. Those farther away follow with the reader. */
    private const int OVERVIEW_BATCHES = 10;

    public function __construct(
        private PagePictureFiles $files,
        private PagePictureBatchesInterface $batches,
        private BatchWait $wait,
    ) {
    }

    #[\Override]
    public function page(DocumentSource $source, int $pageCount, int $page, int $width): string
    {
        $picture = $this->result($source, $pageCount, $page, $width);
        if ($width !== self::OVERVIEW_WIDTH) {
            $this->prepareOverview($source, $pageCount, $page);
        }

        return $picture;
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
        $picture = $this->files->read($batch, $page) ?? $this->wait->for($batch, $page, fn (): ?string => $this->files->read($batch, $page));
        if ($page > $batch->lastPage - self::LAST_PAGES) {
            $this->prepare($batch->following($pageCount));
        }

        return $picture;
    }

    /**
     * Somebody reads the file, so its overview is soon wanted, and a small picture stands for a page that is still
     * being drawn. They are drawn while nobody waits for anything, from this page on.
     */
    private function prepareOverview(DocumentSource $source, int $pageCount, int $page): void
    {
        $near = PagePictureBatch::around($source, $pageCount, $page, self::OVERVIEW_WIDTH);
        if ($this->files->holds($near, $page)) {
            return;
        }
        $left = self::OVERVIEW_BATCHES;
        for ($batch = $near; $batch !== null && $left > 0; $batch = $batch->following($pageCount), --$left) {
            $this->prepare($batch);
        }
        for ($batch = $near->preceding(); $batch !== null && $left > 0; $batch = $batch->preceding(), --$left) {
            $this->prepare($batch);
        }
    }

    private function prepare(?PagePictureBatch $batch): void
    {
        if ($batch !== null && !array_all(range($batch->firstPage, $batch->lastPage), fn (int $page): bool => $this->files->holds($batch, $page))) {
            $this->batches->admit($batch);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book;

use App\Transcode\Application\DTO\PagePictureBatch;
use App\Transcode\Application\Port\Document\BookBusyException;
use App\Transcode\Application\Port\Document\BookFailedException;
use App\Transcode\Application\Port\Document\DocumentSource;
use App\Transcode\Application\Port\Document\PagePictureBusyException;
use App\Transcode\Application\Port\Document\PagePictureFailedException;
use App\Transcode\Application\Port\Document\PreparedBookFile;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use App\Transcode\Application\Port\PagePictureBatchesInterface;
use App\Transcode\Infrastructure\PagePicture\BatchWait;
use App\Transcode\Infrastructure\Storage\PreparedBookFiles;

/** The web server's side of the prepared books: it queues a book for the media worker and waits for its folder. */
final readonly class PreparedBooks implements PreparedBooksInterface
{
    /** The names of the prepared form, so that no other one becomes a path. */
    private const string NAME = '~^(?:[1-9]\d{0,4}\.xhtml|s/[1-9]\d{0,5}\.css|r/[1-9]\d{0,5}\.(?:jpg|png|gif|webp|avif|svg|ttf|otf|ttc|woff|woff2))$~D';

    private const array MEDIA_TYPES = [
        'xhtml' => 'application/xhtml+xml',
        'css' => 'text/css',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'svg' => 'image/svg+xml',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'ttc' => 'font/collection',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
    ];

    public function __construct(
        private PreparedBookFiles $files,
        private PagePictureBatchesInterface $batches,
        private BatchWait $wait,
    ) {
    }

    #[\Override]
    public function open(DocumentSource $source): void
    {
        $this->folder($source);
    }

    #[\Override]
    public function file(DocumentSource $source, string $name): ?PreparedBookFile
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $path = $this->folder($source) . '/' . $name;
        clearstatcache(true, $path);

        return is_file($path) ? new PreparedBookFile($path, self::MEDIA_TYPES[pathinfo($name, PATHINFO_EXTENSION)]) : null;
    }

    private function folder(DocumentSource $source): string
    {
        $folder = $this->files->read($source);
        if ($folder !== null) {
            return $folder;
        }
        $batch = PagePictureBatch::ofBook($source);
        $this->batches->admit($batch);
        try {
            return $this->wait->for($batch, fn (): ?string => $this->files->read($source));
        } catch (PagePictureBusyException) {
            throw new BookBusyException();
        } catch (PagePictureFailedException $failure) {
            throw new BookFailedException($failure->outcome);
        }
    }
}

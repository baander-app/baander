<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

/**
 * The files that a client shows of a book: sections, styles, pictures and fonts, rebuilt from what is
 * allowed when a reader first opens the book, and kept for the next reader.
 */
interface PreparedBooksInterface
{
    /** Counts up when the rebuilding changes what a section holds, and with it the count of its characters. */
    public const int VERSION = 1;

    /**
     * Waits while the book is prepared.
     *
     * @throws BookFailedException when it could not be prepared; the next call tries again, unless
     *                             it ended its worker three times, which stands for a day
     * @throws BookBusyException   when it was not prepared in time; it stays in the queue
     */
    public function open(DocumentSource $source): void;

    /**
     * A file of the book by its name in the prepared form, such as `3.xhtml`, `s/1.css` or `r/12.jpg`. Prepares
     * the book again when the cache has lost it.
     *
     * @return PreparedBookFile|null null when the book has no file of this name
     *
     * @throws BookFailedException
     * @throws BookBusyException
     */
    public function file(DocumentSource $source, string $name): ?PreparedBookFile;
}

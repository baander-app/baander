<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

/**
 * Asks an untrusted PDF for its pages, its text and pictures of its pages. A call runs a program that
 * sees the file and a scratch folder alone and ends after 30 seconds at most. A path is absolute and
 * resolved: a path that leads through a link, or to anything but a file, raises a RuntimeException.
 */
interface PdfDocumentPortInterface
{
    /** @throws RuntimeException */
    public function pages(string $path): DocumentPages;

    /**
     * The text of all pages. Unlike the other calls it runs one program per 100 pages, each within its own
     * time limit; together they end after five minutes, or once the text passes 8 MiB.
     *
     * @param int $pageCount as pages() counted them
     *
     * @throws RuntimeException
     */
    public function text(string $path, int $pageCount): PdfText;

    /**
     * The first page as a JPEG of the given width.
     *
     * @throws RuntimeException
     */
    public function cover(string $path, int $width): DocumentCover;

    /**
     * Draws the pages from `$first` to `$last` in order, as JPEG files of the given width in `$directory`,
     * which holds no picture of these pages yet.
     *
     * @param callable(array<int, string>): bool $follow gets the files of the pages finished since its last
     *                                                   call, by page number, several times a second while
     *                                                   the run lasts and once at its end; it may move the
     *                                                   files, and its answer false stops the run
     *
     * @return DocumentOutcome|null null when `$follow` stopped the run; pages it got before a failure are complete
     *
     * @throws RuntimeException
     */
    public function draw(string $path, int $first, int $last, int $width, string $directory, callable $follow): ?DocumentOutcome;

    /**
     * The words of the pages from `$first` to `$last`, as PageWordsInterface describes them. Two programs run
     * one after the other, each within its own time limit.
     *
     * @param string                                                                                              $directory an empty folder for the run
     * @param callable(): bool                                                                                    $follow    asked several times a second while a program runs; false stops the run
     * @param callable(int, list<array{text: string, box: array{int, int, int, int}, line: int, block: int}>): void $keep      gets the words of each page, an empty list for a page without any, once all pages are read
     *
     * @return DocumentOutcome|null null when `$follow` stopped the run
     *
     * @throws RuntimeException
     */
    public function words(string $path, int $first, int $last, string $directory, callable $follow, callable $keep): ?DocumentOutcome;

    /**
     * The words that can be seen on a page, read from a picture of it: for a page whose text the file does not
     * hold. Danish, English, German, Norwegian and Swedish are known. Some words are wrong or missing. Takes
     * seconds, and runs at the lowest priority; a slow server gets two minutes for the words. `LimitReached` also
     * says that the program failed on the picture, which another attempt can change.
     *
     * @throws RuntimeException
     */
    public function recognize(string $path, int $page): PdfPageWords;
}

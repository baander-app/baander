<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Pdf;

use RuntimeException;

/**
 * Asks an untrusted PDF for its pages, its text and pictures of its pages. Each call runs one program that
 * sees the file and a scratch folder alone and ends after 30 seconds at most. A path is absolute and
 * resolved: a path that leads through a link, or to anything but a file, raises a RuntimeException.
 */
interface PdfDocumentPortInterface
{
    /** @throws RuntimeException */
    public function pages(string $path): PdfPages;

    /** @throws RuntimeException */
    public function text(string $path): PdfText;

    /**
     * The first page as a JPEG of the given width.
     *
     * @throws RuntimeException
     */
    public function cover(string $path, int $width): PdfCover;

    /**
     * Draws the pages from `$first` to `$last` in order, as JPEG files of the given width in `$directory`,
     * which holds no picture of these pages yet.
     *
     * @param callable(array<int, string>): bool $follow gets the files of the pages finished since its last
     *                                                   call, by page number, several times a second while
     *                                                   the run lasts and once at its end; it may move the
     *                                                   files, and its answer false stops the run
     *
     * @return PdfOutcome|null null when `$follow` stopped the run; pages it got before a failure are complete
     *
     * @throws RuntimeException
     */
    public function draw(string $path, int $first, int $last, int $width, string $directory, callable $follow): ?PdfOutcome;
}

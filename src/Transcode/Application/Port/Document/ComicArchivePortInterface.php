<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

/**
 * Asks an untrusted comic, an archive with a picture for each page, for its pages and pictures of them. A
 * call runs programs that see the file and a scratch folder alone, each within a time limit. A path is
 * absolute and resolved, as for PdfDocumentPortInterface.
 */
interface ComicArchivePortInterface
{
    /** @throws RuntimeException */
    public function read(string $path): ComicPages;

    /**
     * The first page as a JPEG that is at most this wide.
     *
     * @throws RuntimeException
     */
    public function cover(string $path, int $width): DocumentCover;

    /**
     * Draws the pages, each as a JPEG that is at most this wide, in `$directory`, which is empty. A page that
     * cannot be drawn costs only itself.
     *
     * @param non-empty-list<int>                $pages   in the order in which a reader wants them
     * @param callable(array<int, string>): bool $follow  as for PdfDocumentPortInterface::draw()
     *
     * @return DocumentOutcome|null null when `$follow` stopped the run; `Done` only when every page was drawn
     *
     * @throws RuntimeException
     */
    public function draw(string $path, array $pages, int $width, string $directory, callable $follow): ?DocumentOutcome;
}

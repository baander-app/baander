<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use RuntimeException;

/**
 * Reads an untrusted EPUB book for the import. The archive is unpacked by a confined program, and its
 * documents are read by a PHP process of its own, each within a limit on time and memory. A path is
 * absolute and resolved, as for PdfDocumentPortInterface.
 */
interface BookDocumentPortInterface
{
    /** @throws RuntimeException */
    public function read(string $path): BookContents;

    /**
     * The picture that the book names as its cover, as a JPEG that is at most this wide. `Damaged` also
     * stands for a book without one.
     *
     * @throws RuntimeException
     */
    public function cover(string $path, int $width): DocumentCover;
}

<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Pdf;

use InvalidArgumentException;

/** Pictures of the pages of a PDF, drawn when a reader asks for them and kept for the next reader. */
interface PagePicturesInterface
{
    /** The widths in pixels that a page is drawn at. */
    public const array WIDTHS = [1600, 2400];

    /**
     * The JPEG of a page. Waits while the page is drawn; the pages around it follow without a wait.
     *
     * @param string $sourcePath the real path of the file
     * @param string $sourceHash the digest of its content, which names the pictures of every copy of the file
     *
     * @return string the absolute path of a complete picture, which can leave the cache at any time
     *
     * @throws InvalidArgumentException   when the width is not offered or the file has no such page
     * @throws PagePictureFailedException when the page could not be drawn; the next call tries again
     * @throws PagePictureBusyException   when the page was not drawn in time; it stays in the queue
     */
    public function page(string $sourcePath, string $sourceHash, int $pageCount, int $page, int $width): string;
}

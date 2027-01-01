<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use InvalidArgumentException;

/** Pictures of the pages of a PDF or a comic, drawn when a reader asks for them and kept for the next reader. */
interface PagePicturesInterface
{
    /** The width in pixels for an overview of a whole document. */
    public const int OVERVIEW_WIDTH = 240;

    /** The widths in pixels that a page is drawn at. */
    public const array WIDTHS = [self::OVERVIEW_WIDTH, 1600, 2400];

    /**
     * The JPEG of a page. Waits while the page is drawn; the pages around it follow without a wait, and so do the
     * small pictures of the pages near it.
     *
     * @return string the absolute path of a complete picture, which can leave the cache at any time
     *
     * @throws InvalidArgumentException   when the width is not offered or the file has no such page
     * @throws PagePictureFailedException when the page could not be drawn; the next call tries again, unless
     *                                    it ended its worker three times, which stands for a day
     * @throws PagePictureBusyException   when the page was not drawn in time; it stays in the queue
     */
    public function page(DocumentSource $source, int $pageCount, int $page, int $width): string;
}

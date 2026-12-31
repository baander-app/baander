<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use InvalidArgumentException;

/** The words on the pages of a PDF with their places, read when a reader asks for them and kept beside the page pictures. */
interface PageWordsInterface
{
    /** A page can hold more; the rest is left out. */
    public const int MAX_WORDS = 5000;

    /**
     * The words of a page in reading order. Waits while they are read; those of the pages around it follow
     * without a wait.
     *
     * @return list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> the text as it
     *         stands in the file, untrusted and in UTF-8; the box as left, top, right and bottom in
     *         ten-thousandths of the page as PagePicturesInterface draws it; line and paragraph counted over the page
     *
     * @throws InvalidArgumentException   when the file has no such page
     * @throws PagePictureFailedException when the words could not be read; the next call tries again, unless
     *                                    it ended its worker three times, which stands for a day
     * @throws PagePictureBusyException   when they were not read in time; the page stays in the queue
     */
    public function words(DocumentSource $source, int $pageCount, int $page): array;
}

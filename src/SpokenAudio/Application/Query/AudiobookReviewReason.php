<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** Why an administrator should look at a file or a book. */
enum AudiobookReviewReason: string
{
    case Damaged = 'damaged';
    case Unsupported = 'unsupported';
    /** Neither the tags nor the folders of the book name an author. */
    case NoAuthor = 'no_author';
}

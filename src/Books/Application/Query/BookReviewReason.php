<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

enum BookReviewReason: string
{
    case Damaged = 'damaged';
    case Protected = 'protected';
    case Unsupported = 'unsupported';
    /** Neither the files nor their names say who wrote the book. */
    case NoAuthor = 'no_author';
    /** Another book has the same title and names the same edition, and its text is different. */
    case SameEdition = 'same_edition';
}

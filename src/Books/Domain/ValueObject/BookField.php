<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** What an administrator can correct in a book. A corrected field is locked: no import changes it afterwards. */
enum BookField: string
{
    case Title = 'title';
    case Authors = 'authors';
    /** The series with the number that the book has in it. */
    case Series = 'series';
}

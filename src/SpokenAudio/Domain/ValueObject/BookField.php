<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What an administrator can correct in a book. A corrected field is locked: no import changes it afterwards. */
enum BookField: string
{
    case Title = 'title';
    case Subtitle = 'subtitle';
    case Authors = 'authors';
    case Narrators = 'narrators';
    /** The series with the book's place in it. */
    case Series = 'series';
    case Year = 'year';
    case Publisher = 'publisher';
    case Description = 'description';
    case Cover = 'cover';
}

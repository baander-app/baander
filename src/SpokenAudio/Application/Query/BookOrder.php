<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

enum BookOrder: string
{
    case Title = 'title_asc';
    case TitleDescending = 'title_desc';
    /** Under each author the series, with their books in order, and then the other books. */
    case Author = 'author_asc';
    case Added = 'added_desc';
    case Place = 'place_asc';
}

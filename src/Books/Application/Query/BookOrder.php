<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

enum BookOrder: string
{
    case Title = 'title_asc';
    case TitleDescending = 'title_desc';
    /** Under each author the series, with their books in order, and then the other books. */
    case Author = 'author_asc';
    case Added = 'added_desc';
    /** By the number in the series. */
    case Number = 'number_asc';
}

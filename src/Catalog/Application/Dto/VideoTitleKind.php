<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

/** What a video plays as; the values are the title kinds the progress route takes. */
enum VideoTitleKind: string
{
    case Movie = 'movie';
    case Episode = 'episode';
    /** An extra of a movie or a series, such as a trailer or a disc's bonus title. */
    case Extra = 'extra';
}

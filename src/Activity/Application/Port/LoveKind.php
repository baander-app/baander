<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

enum LoveKind
{
    case Song;
    case Album;
    case Artist;
    case Movie;

    /** A magazine or newspaper title of Reading. */
    case Publication;

    /** A book of Books. */
    case Book;
}

<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

enum LoveKind
{
    case Song;
    case Album;
    case Artist;
    case Movie;
}

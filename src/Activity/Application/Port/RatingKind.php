<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

enum RatingKind
{
    case Song;
    case Album;
    case Artist;
}

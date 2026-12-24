<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

/** The orders in which the Subsonic-compatible API lists albums. */
enum SubsonicAlbumOrder
{
    case Newest;
    case Title;
    case Artist;
    case Year;
    case YearDescending;
    case Random;
}

<?php

declare(strict_types=1);

namespace App\Shared\Application\Http;

/**
 * The route default of an API whose protocol writes by GET, as Subsonic's does. Its requests are not safe to repeat
 * because of their method: each time a scrobble is sent, it counts a play.
 */
final class WritesByGet
{
    public const string ATTRIBUTE = '_writes_by_get';
}

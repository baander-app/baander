<?php

declare(strict_types=1);

namespace App\Media\Application\Port;

use App\Shared\Application\Exception\ConflictException;

final class PlaybackMediaUnavailable extends ConflictException
{
    public function __construct()
    {
        parent::__construct('Playback media is unavailable.');
    }
}

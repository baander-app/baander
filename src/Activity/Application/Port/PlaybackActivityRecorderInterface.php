<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** Records a completed song play for an account outside an HTTP player request, such as a Subsonic scrobble. */
interface PlaybackActivityRecorderInterface
{
    public function recordSongPlay(Uuid $userId, Uuid $songId, ?string $platform = null, ?string $player = null): void;
}

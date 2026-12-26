<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\Exception\MemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** Records a completed song play for an account outside an HTTP player request, such as a Subsonic scrobble. */
interface PlaybackActivityRecorderInterface
{
    /**
     * @param DateTimeImmutable|null $playedAt when the song was played, for a play reported later; null for now
     *
     * @throws NotFoundException   when the song no longer exists
     * @throws MemberGoneException when the account no longer exists
     */
    public function recordSongPlay(
        Uuid $userId,
        Uuid $songId,
        Uuid $albumId,
        ?string $player = null,
        ?DateTimeImmutable $playedAt = null,
    ): void;
}

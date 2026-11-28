<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface SeriesViewingProgressPortInterface
{
    /** Requires the caller's transaction and series lock, after accepting personal playback. */
    public function recordPlayback(Uuid $memberId, Uuid $seriesId, DateTimeImmutable $reportedAt, ?Uuid $completedEpisodeId = null): void;
}

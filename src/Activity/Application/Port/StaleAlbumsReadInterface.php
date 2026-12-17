<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\DTO\StaleAlbumPlays;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

interface StaleAlbumsReadInterface
{
    /**
     * The member's albums whose newest song play lies before the cutoff, most played first. Only
     * song activities that name an album count.
     *
     * @return list<StaleAlbumPlays>
     */
    public function lastPlayedBefore(Uuid $member, DateTimeImmutable $cutoff, int $limit): array;
}

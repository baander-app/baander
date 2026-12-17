<?php

declare(strict_types=1);

namespace App\Activity\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A member's plays of one album, summed over its songs. */
final readonly class StaleAlbumPlays
{
    public function __construct(
        public Uuid $albumId,
        public DateTimeImmutable $lastPlayedAt,
        public int $playCount,
    ) {}
}

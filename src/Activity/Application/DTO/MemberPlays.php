<?php

declare(strict_types=1);

namespace App\Activity\Application\DTO;

use DateTimeImmutable;

/** How often a member has played a song, or the songs of an album together, and when last. */
final readonly class MemberPlays
{
    public function __construct(
        public int $count,
        public DateTimeImmutable $lastPlayedAt,
    ) {
    }
}

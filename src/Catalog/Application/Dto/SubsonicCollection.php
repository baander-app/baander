<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use DateTimeImmutable;

/** The music a member can read, as a whole. */
final readonly class SubsonicCollection
{
    /** @param DateTimeImmutable|null $changedAt the newest scan or album change; null for an empty collection */
    public function __construct(
        public int $songCount,
        public bool $scanning,
        public ?DateTimeImmutable $changedAt,
    ) {
    }
}

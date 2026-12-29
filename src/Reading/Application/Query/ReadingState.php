<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use DateTimeImmutable;

/** Where a member stands in an issue. Without a page the issue opens at its first one. */
final readonly class ReadingState
{
    public function __construct(
        public ?int $page = null,
        public ?DateTimeImmutable $readAt = null,
        public ?DateTimeImmutable $updatedAt = null,
    ) {
    }
}

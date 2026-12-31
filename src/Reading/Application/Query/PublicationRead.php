<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use DateTimeImmutable;

/** What marking all issues of a title as read changed. The time names these issues, since each of them carries it. */
final readonly class PublicationRead
{
    /** @param array<string, int> $places the page at which the member had stopped, by the public ID of the issue */
    public function __construct(
        public DateTimeImmutable $readAt,
        public int $issues,
        public array $places,
    ) {
    }
}

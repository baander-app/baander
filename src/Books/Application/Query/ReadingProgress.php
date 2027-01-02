<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** How far a member is in a book. */
#[Exclude]
final readonly class ReadingProgress
{
    /** @param ?float $share of the book up to the end of what was in sight at the member's place, from 0 to 1; null without a place, when it opens at its beginning */
    public function __construct(
        public ?float $share = null,
        public ?DateTimeImmutable $readAt = null,
        public ?DateTimeImmutable $updatedAt = null,
    ) {
    }
}

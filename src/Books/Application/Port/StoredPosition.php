<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Domain\ValueObject\Anchor;
use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Where a member stopped in a book, in the count of the text that they read then. */
#[Exclude]
final readonly class StoredPosition
{
    public function __construct(
        public ?Anchor $anchor = null,
        public ?DateTimeImmutable $readAt = null,
        public ?DateTimeImmutable $updatedAt = null,
    ) {
    }
}

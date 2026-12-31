<?php

declare(strict_types=1);

namespace App\Books\Domain\Model;

use App\Books\Domain\ValueObject\Anchor;
use App\Books\Domain\ValueObject\Highlight;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/**
 * What a member marked in a book, with an optional note: a place with a bookmark, or the passage that begins there
 * with a highlight. It belongs to the book and not to one of its files, and is found again by its words when the
 * text changes. Joined books keep all of their marks, and joined notes all of their text, so both can pass the
 * limits in MarkText.
 */
final readonly class BookMark
{
    public function __construct(
        public PublicId $publicId,
        public Anchor $anchor,
        public ?string $note,
        public ?Highlight $highlight,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}

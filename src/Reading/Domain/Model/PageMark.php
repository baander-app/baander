<?php

declare(strict_types=1);

namespace App\Reading\Domain\Model;

use App\Reading\Domain\ValueObject\Passage;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/**
 * What a member marked on a page, with an optional note: the page itself with a bookmark, or a passage of
 * it with a highlight. It belongs to the issue and not to one of its files. A shorter file can leave it
 * on a page that the issue no longer has. Joined issues keep all of their marks, and joined notes all of
 * their text, so both can pass the limits in MarkText.
 */
final readonly class PageMark
{
    public function __construct(
        public PublicId $publicId,
        public int $page,
        public ?string $note,
        public ?Passage $passage,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}

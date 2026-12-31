<?php

declare(strict_types=1);

namespace App\Books\Domain\Model;

use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookField;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class BookState
{
    /** @param list<BookField> $lockedFields */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $libraryId,
        /** The title is never null here. */
        public BookFacts $facts,
        public array $lockedFields,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}

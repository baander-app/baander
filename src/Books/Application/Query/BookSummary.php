<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A book as lists show it. What depends on the file is that of its best one. */
#[Exclude]
final readonly class BookSummary
{
    /** @param ?BookCondition $condition null when none of the book's files is there */
    public function __construct(
        public string $publicId,
        public string $libraryPublicId,
        public BookFacts $facts,
        public ?string $coverPublicId,
        public ?BookCondition $condition,
        public bool $isLoved,
        public ReadingProgress $reading,
    ) {
    }
}

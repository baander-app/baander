<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A book that an administrator should look at. */
#[Exclude]
final readonly class BookReview
{
    /**
     * @param string       $path  of the file, below the folder of the library
     * @param ?BookSummary $other the older book of the same edition; null for every other reason
     */
    public function __construct(
        public BookSummary $book,
        public string $filePublicId,
        public string $path,
        public BookReviewReason $reason,
        public ?BookSummary $other,
    ) {
    }
}

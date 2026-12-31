<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use App\Books\Domain\ValueObject\BookLayout;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A book that a member opens. */
#[Exclude]
final readonly class BookDetail
{
    /** @param ?string $revision names the text whose places the layout counts, and the files prepared from it; null unless the book is readable */
    public function __construct(
        public BookSummary $summary,
        public BookLayout $layout,
        public ?string $revision,
        public ReadingState $reading,
        public bool $canDownload,
    ) {
    }
}

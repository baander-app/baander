<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** What a book holds. */
#[Exclude]
final readonly class BookContents
{
    /**
     * @param list<BookSection> $sections in the order of the package; at least one when the outcome is `Done`
     *                                    and none otherwise
     * @param list<BookChapter> $chapters in the order of the book's own contents
     * @param BookPlace|null    $backMatter where the notes, the index and the like begin, when the book says so
     */
    public function __construct(
        public DocumentOutcome $outcome,
        public BookStatement $statement = new BookStatement(),
        public array $sections = [],
        public array $chapters = [],
        public ?BookPlace $backMatter = null,
    ) {
    }
}

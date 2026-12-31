<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** An author or a series, with the number of the books that are there. */
#[Exclude]
final readonly class BookGroup
{
    /**
     * @param string       $name          the spelling that most of the books use
     * @param ?string      $coverPublicId of the first book
     * @param list<string> $authors       of the first book of a series; empty for an author
     */
    public function __construct(
        public string $name,
        public int $bookCount,
        public ?string $coverPublicId,
        public array $authors = [],
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** An author or a series, with the number of the books that are there. */
final readonly class BookGroup
{
    /**
     * @param string       $name          the spelling that most of the books use
     * @param ?string      $coverPublicId of the first book that has a cover
     * @param list<string> $authors       of the first book of a series; empty for an author
     */
    public function __construct(
        public string $name,
        public int $bookCount,
        public ?string $coverPublicId,
        public array $authors = [],
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Books\Application\Query;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class MatchingBook
{
    /**
     * @param int              $passages in how many passages of the book the words stand
     * @param list<PlacedFind> $finds    the best, in the order of the book
     */
    public function __construct(
        public BookSummary $book,
        public int $passages,
        public array $finds,
    ) {
    }
}

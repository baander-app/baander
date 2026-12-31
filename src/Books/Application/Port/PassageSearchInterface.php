<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SearchedWords;

/**
 * Finds the passages that hold every word. A book answers from the file that the reader shows, whose places these are.
 *
 * @phpstan-type FoundPassage array{section: int, start: int, end: int}
 */
interface PassageSearchInterface
{
    /** Of one book in a search over all of them. */
    public const int BEST_PASSAGES = 3;

    /**
     * The books with the most passages first.
     *
     * @return array{total: int, books: list<array{book: string, passages: int, best: list<FoundPassage>}>} the
     *     page of books by their public IDs, each with its BEST_PASSAGES best passages in the order of the book, and
     *     how many books there are in all
     */
    public function books(SearchedWords $words, SearchOptions $options, LibraryReadScope $scope): array;
}

<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Application\Exception\WordsTooCommonException;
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

    /** Counting more of them for each book takes a second and longer, in which a worker of the web server answers nobody else. */
    public const int MOST_PASSAGES = 100_000;

    /**
     * The books with the most passages first.
     *
     * @return array{total: int, books: list<array{book: string, passages: int, best: list<FoundPassage>}>} the
     *     page of books by their public IDs, each with its BEST_PASSAGES best passages in the order of the book, and
     *     how many books there are in all
     *
     * @throws WordsTooCommonException when more than MOST_PASSAGES passages hold the words, whoever may read them
     */
    public function books(SearchedWords $words, SearchOptions $options, LibraryReadScope $scope): array;
}

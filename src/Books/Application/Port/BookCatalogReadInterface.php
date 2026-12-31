<?php

declare(strict_types=1);

namespace App\Books\Application\Port;

use App\Books\Application\Query\AdministeredBook;
use App\Books\Application\Query\BookGroup;
use App\Books\Application\Query\BookListing;
use App\Books\Application\Query\BookReview;
use App\Books\Application\Query\BookSummary;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Lists of the books that can be read. A book is listed while one of its files is there. Reading states and loves
 * are those of the member; without one, nothing was read.
 */
interface BookCatalogReadInterface
{
    /**
     * Every word of the query is part of the title, the series or the name of an author, whichever way one spells
     * `ø` or `é`.
     *
     * @return SearchResult its items are {@see BookSummary}
     */
    public function books(BookListing $listing, LibraryReadScope $scope, ?Uuid $member): SearchResult;

    /**
     * Books in which the member stopped at a place, the last reported first.
     *
     * @return SearchResult its items are {@see BookSummary}
     */
    public function continueReading(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult;

    /** @return SearchResult its items are {@see BookGroup}, by name */
    public function authors(SearchOptions $options, LibraryReadScope $scope, ?PublicId $library = null): SearchResult;

    /** @return SearchResult its items are {@see BookGroup}, by name */
    public function series(SearchOptions $options, LibraryReadScope $scope, ?PublicId $library = null): SearchResult;

    /**
     * @param list<string> $books public IDs
     *
     * @return array<string, BookSummary> by public ID, without the books that are not listed
     */
    public function summaries(array $books, LibraryReadScope $scope, ?Uuid $member): array;

    /** A book with its files and what was corrected, also when none of the files is there. */
    public function administered(PublicId $book): ?AdministeredBook;

    /**
     * Files that are there and cannot be read, books whose author nothing names, and books that name one edition
     * and have different texts, by the title of the book.
     *
     * @return SearchResult its items are {@see BookReview}
     */
    public function reviews(SearchOptions $options): SearchResult;
}

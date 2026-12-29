<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Query\BookGroup;
use App\SpokenAudio\Application\Query\BookListing;
use App\SpokenAudio\Application\Query\ListenedBook;
use App\SpokenAudio\Application\Query\ListenedBookDetail;

/** What members see of the books in the libraries that they can open. A book none of whose files is there is left out. */
interface MemberAudiobooksInterface
{
    /**
     * Every word of the query is part of the title, the series, or the name of an author or a narrator.
     *
     * @return SearchResult its items are {@see ListenedBook}
     */
    public function books(BookListing $listing, LibraryReadScope $scope, Uuid $member): SearchResult;

    /** Null also when none of the files that are there can be played. */
    public function book(PublicId $id, LibraryReadScope $scope, Uuid $member): ?ListenedBookDetail;

    /**
     * Books with a stored place, the last played first.
     *
     * @return SearchResult its items are {@see ListenedBook}
     */
    public function continueListening(SearchOptions $options, LibraryReadScope $scope, Uuid $member): SearchResult;

    /** @return SearchResult its items are {@see BookGroup}, by name */
    public function authors(SearchOptions $options, LibraryReadScope $scope, ?PublicId $library = null): SearchResult;

    /** @return SearchResult its items are {@see BookGroup}, by name */
    public function series(SearchOptions $options, LibraryReadScope $scope, ?PublicId $library = null): SearchResult;
}

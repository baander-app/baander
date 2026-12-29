<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\SpokenAudio\Application\Query\AudiobookDetail;
use App\SpokenAudio\Application\Query\AudiobookReview;
use App\SpokenAudio\Application\Query\AudiobookSummary;

/** What administrators see of the audiobooks, over every library. */
interface AudiobookCatalogReadInterface
{
    /**
     * Books that have a file which is there, by title. Every word of the query is part of the title,
     * the series, or the name of an author or a narrator.
     *
     * @return SearchResult its items are {@see AudiobookSummary}
     */
    public function books(SearchOptions $options, ?PublicId $library = null): SearchResult;

    /** Also answers a book none of whose files is there. */
    public function book(PublicId $id): ?AudiobookDetail;

    /**
     * Files that are there and cannot be played, and books whose author nothing names, by the title of the book.
     *
     * @return SearchResult its items are {@see AudiobookReview}
     */
    public function reviews(SearchOptions $options): SearchResult;
}

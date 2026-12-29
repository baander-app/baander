<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Application\Query\IssueDetail;
use App\Reading\Application\Query\IssueReview;
use App\Reading\Application\Query\IssueSummary;
use App\Reading\Application\Query\PublicationSummary;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Lists of what can be read. An issue is listed while one of its files is there, and a publication
 * while it has such an issue. Reading states are those of the member; without one, nothing was read.
 */
interface ReadingCatalogReadInterface
{
    /**
     * By title; the query searches in titles.
     *
     * @return SearchResult its items are {@see PublicationSummary}
     */
    public function publications(SearchOptions $options, LibraryReadScope $scope, ?Uuid $member, ?PublicId $library = null): SearchResult;

    /** @param bool $administered also answers a publication none of whose files is there */
    public function publication(PublicId $id, LibraryReadScope $scope, ?Uuid $member, bool $administered = false): ?PublicationSummary;

    /**
     * Newest first.
     *
     * @return SearchResult|null its items are {@see IssueSummary}; null when the publication is not listed
     */
    public function issues(PublicId $publication, SearchOptions $options, LibraryReadScope $scope, ?Uuid $member): ?SearchResult;

    /** @param bool $administered also answers an issue none of whose files is there, and lists the files */
    public function issue(PublicId $id, LibraryReadScope $scope, ?Uuid $member, bool $administered = false): ?IssueDetail;

    /**
     * Issues at whose pages the member stopped, the last reported first.
     *
     * @return SearchResult its items are {@see IssueSummary}
     */
    public function continueReading(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult;

    /**
     * Files that are there and cannot be read, or whose issue nothing names.
     *
     * @return SearchResult its items are {@see IssueReview}
     */
    public function reviews(SearchOptions $options, ?Uuid $member): SearchResult;
}

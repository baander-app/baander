<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Domain\ValueObject\SearchedWords;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface PageSearchInterface
{
    public const int MAX_PAGES = 50;

    /** In characters. The lines come from here: a hostile PDF can hold megabytes of text on one page. */
    public const int TEXT_LENGTH = 50_000;

    /**
     * The pages that hold every word, those with the most matches first and among equals those of
     * newer issues. An issue answers from the file that the reader shows, whose page numbers these are.
     *
     * @param PublicId|null $issue null searches all issues of the scope
     *
     * @return array{total: int, pages: list<array{issue: string, page: int, text: string}>} at most MAX_PAGES
     *     pages with the public ID of their issue, and how many there are in all
     */
    public function pages(SearchedWords $words, LibraryReadScope $scope, ?PublicId $issue = null): array;
}

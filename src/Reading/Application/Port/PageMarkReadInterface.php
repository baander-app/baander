<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Domain\Model\PageMark;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

interface PageMarkReadInterface
{
    /** @return list<PageMark> by page, then the oldest first */
    public function inIssue(PublicId $issue, Uuid $member): array;

    /**
     * The last changed first, from the issues in the scope whose file is there. The query's words, and
     * what stands in quotation marks, all have to be in the note or the passage, in any order and case.
     *
     * @return array{total: int, marks: list<array{issue: string, mark: PageMark}>} the issue by its public ID
     */
    public function everywhere(Uuid $member, SearchOptions $options, LibraryReadScope $scope): array;
}

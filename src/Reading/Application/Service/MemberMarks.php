<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\PageMarkReadInterface;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Query\MarkInIssue;
use App\Reading\Domain\Model\PageMark;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** A member's own marks in the issues that the member can open. The others are kept and not answered. */
final readonly class MemberMarks
{
    public function __construct(
        private PageMarkReadInterface $marks,
        private IssueCopyResolverInterface $copies,
        private ReadingCatalogReadInterface $catalog,
    ) {
    }

    /**
     * @return list<PageMark> by page, then the oldest first
     *
     * @throws NotFoundException
     */
    public function inIssue(PublicId $issue, LibraryReadScope $scope, Uuid $member): array
    {
        return $this->copies->best($issue, $scope) === null
            ? throw ReadingNotFoundException::issue($issue)
            : $this->marks->inIssue($issue, $member);
    }

    /** @return SearchResult the last changed first; its items are {@see MarkInIssue} */
    public function everywhere(Uuid $member, SearchOptions $options, LibraryReadScope $scope): SearchResult
    {
        $found = $this->marks->everywhere($member, $options, $scope);
        $issues = $this->catalog->summaries(array_column($found['marks'], 'issue') |> array_unique(...) |> array_values(...), $scope, $member);
        $marks = [];
        foreach ($found['marks'] as ['issue' => $issue, 'mark' => $mark]) {
            // An issue can lose its file between the two reads.
            if (isset($issues[$issue])) {
                $marks[] = new MarkInIssue($mark, $issues[$issue]);
            }
        }

        return SearchResult::create($marks, $found['total']);
    }
}

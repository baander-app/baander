<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\PageSearchInterface;
use App\Reading\Application\Port\ReadingCatalogReadInterface;
use App\Reading\Application\Query\MatchingIssue;
use App\Reading\Application\Query\MatchingPage;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FoundLine;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SearchedWords;

/** Finds words on the pages of issues. Of more than PageSearchInterface::MAX_PAGES pages it answers the best. */
final readonly class IssueTextSearch
{
    /** In characters. A worker of the web server answers nobody else while PostgreSQL looks for the words. */
    public const int MAX_QUERY_LENGTH = 200;

    public function __construct(
        private PageSearchInterface $search,
        private IssueCopyResolverInterface $copies,
        private ReadingCatalogReadInterface $catalog,
    ) {
    }

    /** @return array{total: int, issues: list<MatchingIssue>} the issue with the best page first; `total` counts pages */
    public function inLibraries(string $query, LibraryReadScope $scope, Uuid $member): array
    {
        $words = SearchedWords::in($query);
        $found = $this->search->pages($words, $scope);
        $byIssue = [];
        foreach ($found['pages'] as $page) {
            $byIssue[$page['issue']][] = $page;
        }
        $summaries = $this->catalog->summaries(array_keys($byIssue), $scope, $member);
        $issues = [];
        foreach ($byIssue as $issue => $pages) {
            // An issue can lose its file between the two reads.
            if (isset($summaries[$issue])) {
                $issues[] = new MatchingIssue($summaries[$issue], self::inOrder($pages, $words));
            }
        }

        return ['total' => $found['total'], 'issues' => $issues];
    }

    /**
     * @return array{total: int, pages: list<MatchingPage>} in the order of the issue
     *
     * @throws NotFoundException
     */
    public function inIssue(PublicId $issue, string $query, LibraryReadScope $scope): array
    {
        if ($this->copies->best($issue, $scope) === null) {
            throw ReadingNotFoundException::issue($issue);
        }
        $words = SearchedWords::in($query);
        $found = $this->search->pages($words, $scope, $issue);

        return ['total' => $found['total'], 'pages' => self::inOrder($found['pages'], $words)];
    }

    /**
     * @param list<array{issue: string, page: int, text: string}> $pages
     *
     * @return ($pages is non-empty-list ? non-empty-list<MatchingPage> : list<MatchingPage>)
     */
    private static function inOrder(array $pages, SearchedWords $words): array
    {
        usort($pages, static fn (array $one, array $other): int => $one['page'] <=> $other['page']);

        return array_map(
            static fn (array $page): MatchingPage => new MatchingPage($page['page'], FoundLine::around($page['text'], $words)),
            $pages,
        );
    }
}

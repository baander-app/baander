<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

final readonly class MatchingIssue
{
    /** @param non-empty-list<MatchingPage> $pages in the order of the issue */
    public function __construct(
        public IssueSummary $issue,
        public array $pages,
    ) {
    }
}

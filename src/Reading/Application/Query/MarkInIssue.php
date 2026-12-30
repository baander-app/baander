<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Reading\Domain\Model\PageMark;

final readonly class MarkInIssue
{
    public function __construct(
        public PageMark $mark,
        public IssueSummary $issue,
    ) {
    }
}

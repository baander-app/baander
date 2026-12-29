<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

final readonly class IssueDetail
{
    /**
     * @param list<array{float, float}>  $pageSizes width and height of each page in points
     * @param list<IssueCopyDetail>|null $copies    null unless an administrator reads the issue
     */
    public function __construct(
        public IssueSummary $summary,
        public array $pageSizes,
        public bool $hasText,
        public bool $canDownload,
        public ?array $copies,
    ) {
    }
}

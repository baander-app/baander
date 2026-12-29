<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

/** A file that an administrator should look at. */
final readonly class IssueReview
{
    /** @param string $path below the folder of the library */
    public function __construct(
        public IssueSummary $issue,
        public string $copyPublicId,
        public string $path,
        public IssueReviewReason $reason,
    ) {
    }
}

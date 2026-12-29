<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

enum IssueReviewReason: string
{
    case NoIssueInName = 'no_issue_in_name';
    case Damaged = 'damaged';
    case Encrypted = 'encrypted';
    case Unsupported = 'unsupported';
}

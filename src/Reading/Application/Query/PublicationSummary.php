<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

final readonly class PublicationSummary
{
    public function __construct(
        public string $publicId,
        public string $title,
        public string $libraryPublicId,
        public int $issueCount,
        public int $unreadCount,
        public ?IssueSummary $latestIssue,
    ) {
    }
}

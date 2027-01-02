<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

final readonly class PublicationSummary
{
    /** @param int $startedCount the unread issues in which the member stopped at a page */
    public function __construct(
        public string $publicId,
        public string $title,
        public bool $isRightToLeft,
        public ?string $language,
        public string $libraryPublicId,
        public int $issueCount,
        public int $unreadCount,
        public int $startedCount,
        public bool $isLoved,
        public ?IssueSummary $latestIssue,
    ) {
    }
}

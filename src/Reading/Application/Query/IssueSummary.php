<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueKind;

/** An issue as lists show it. What depends on the file is that of its best copy. */
final readonly class IssueSummary
{
    /**
     * @param int|null           $pageCount null unless the file is readable
     * @param CopyCondition|null $condition null when none of the issue's files is there
     */
    public function __construct(
        public string $publicId,
        public string $publicationPublicId,
        public string $publicationTitle,
        public bool $isRightToLeft,
        public ?string $language,
        public string $libraryPublicId,
        public IssueKind $kind,
        public IssueDesignation $designation,
        public ?int $pageCount,
        public ?string $coverPublicId,
        public ?CopyCondition $condition,
        public ReadingState $reading,
    ) {
    }
}

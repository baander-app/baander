<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\IssueDesignation;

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
        public string $libraryPublicId,
        public IssueDesignation $designation,
        public ?int $pageCount,
        public ?string $coverPublicId,
        public ?CopyCondition $condition,
        public ReadingState $reading,
    ) {
    }
}

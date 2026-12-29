<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use App\Shared\Domain\Model\Uuid;

/** What the import found in a file. Only a readable file has pages and a cover. */
final readonly class IssueContents
{
    /** @param list<array{float, float}> $pageSizes width and height of each page in points */
    public function __construct(
        public CopyCondition $condition,
        public array $pageSizes = [],
        public bool $hasText = false,
        public ?CoverFingerprint $cover = null,
        public ?Uuid $coverImageId = null,
    ) {
    }

    /** Whether both files hold one issue: they have as many pages and show the same cover. */
    public function holdsSameIssueAs(self $other): bool
    {
        return $this->cover !== null
            && $other->cover !== null
            && count($this->pageSizes) === count($other->pageSizes)
            && $this->cover->shows($other->cover);
    }
}

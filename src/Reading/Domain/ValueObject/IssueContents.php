<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use App\Shared\Domain\Model\Uuid;

/** What the import found in a file. Only a readable file has pages and a cover. */
final readonly class IssueContents
{
    /**
     * @param list<array{float, float}> $pageSizes width and height of each page, in points or in the pixels of a comic
     * @param bool                      $fullyRead whether the programs came to an end with the text and the cover too
     * @param StatedIssue|null          $stated    what the file says of itself
     */
    public function __construct(
        public CopyCondition $condition,
        public array $pageSizes = [],
        public bool $hasText = false,
        public ?CoverFingerprint $cover = null,
        public ?Uuid $coverImageId = null,
        public bool $fullyRead = false,
        public ?StatedIssue $stated = null,
    ) {
    }

    /** Whether another import of the same file would find nothing new. */
    public function isComplete(): bool
    {
        return $this->condition === CopyCondition::Readable && $this->fullyRead && $this->coverImageId !== null;
    }
}

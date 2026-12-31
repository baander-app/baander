<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\CoverFingerprint;
use App\Reading\Domain\ValueObject\StatedIssue;

/** What the programs read from a file, before any of it is stored. */
final readonly class ReadIssueFile
{
    /**
     * @param list<array{float, float}> $pageSizes width and height of each page, in points or in the pixels of a comic
     * @param list<string>              $texts     the text of each page; empty for a comic, and when the text could not be read
     * @param bool                      $fullyRead whether the cover and the text of a PDF could be read
     * @param StatedIssue|null          $stated    what a comic says of itself
     */
    public function __construct(
        public CopyCondition $condition,
        public array $pageSizes = [],
        public array $texts = [],
        public ?string $coverJpeg = null,
        public ?CoverFingerprint $cover = null,
        public bool $fullyRead = false,
        public ?StatedIssue $stated = null,
    ) {
    }

    public function hasText(): bool
    {
        return array_any($this->texts, static fn (string $text): bool => trim($text) !== '');
    }
}

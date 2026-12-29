<?php

declare(strict_types=1);

namespace App\Reading\Application\DTO;

use App\Reading\Domain\ValueObject\CopyCondition;
use App\Reading\Domain\ValueObject\CoverFingerprint;

/** What the PDF programs read from a file, before any of it is stored. */
final readonly class ReadIssueFile
{
    /**
     * @param list<array{float, float}> $pageSizes width and height of each page in points
     * @param list<string>              $texts     the text of each page; empty when the text could not be read
     * @param bool                      $fullyRead whether both the text and the cover could be read
     */
    public function __construct(
        public CopyCondition $condition,
        public array $pageSizes = [],
        public array $texts = [],
        public ?string $coverJpeg = null,
        public ?CoverFingerprint $cover = null,
        public bool $fullyRead = false,
    ) {
    }

    public function hasText(): bool
    {
        return array_any($this->texts, static fn (string $text): bool => trim($text) !== '');
    }
}

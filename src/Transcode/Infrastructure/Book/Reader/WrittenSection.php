<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class WrittenSection
{
    /**
     * @param string                                        $xhtml    the rewritten document
     * @param list<array{title: string, level: int, place: int}> $headings
     * @param bool                                          $isBackMatter whether the section calls itself so
     * @param array{float, float}|null                      $size     in CSS pixels, of a page with a fixed layout
     */
    public function __construct(
        public string $xhtml,
        public CharacterCount $count,
        public array $headings,
        public bool $isBackMatter,
        public ?array $size,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A document of a book. Its number is its position in the package's reading order, from 1. */
#[Exclude]
final readonly class BookSection
{
    /**
     * @param string                    $text      the counted characters, one code point each: a run of white space
     *                                             is a space and a picture is U+FFFC, so the character at index n
     *                                             is the one that a BookPlace calls n
     * @param list<int>                 $blocks    the places in the text where a paragraph or another block begins
     * @param bool                      $linear    false for a document that is reached by a link alone
     * @param PageSize|null             $fixedSize in CSS pixels, for a page with a fixed layout
     * @param 'left'|'right'|'center'|null $side   where a page with a fixed layout stands in its pair
     */
    public function __construct(
        public string $text,
        public array $blocks = [],
        public bool $linear = true,
        public ?PageSize $fixedSize = null,
        public ?string $side = null,
    ) {
    }
}

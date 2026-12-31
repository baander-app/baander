<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** A document of a book. */
final readonly class Section
{
    /**
     * @param int                          $length    in characters, counted as places are
     * @param bool                         $isLinear  false for a document that is reached by a link alone
     * @param array{float, float}|null     $fixedSize width and height in CSS pixels, for a page with a fixed layout
     * @param 'left'|'right'|'center'|null $side      where a page with a fixed layout stands in its pair
     */
    public function __construct(
        public int $length,
        public bool $isLinear = true,
        public ?array $fixedSize = null,
        public ?string $side = null,
    ) {
    }
}

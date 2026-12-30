<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

final readonly class PageWord
{
    /**
     * @param string                    $text      as one reads it, without a hyphen that only divides it
     * @param array{int, int, int, int} $box       left, top, right and bottom in ten-thousandths of the drawn page
     * @param int                       $line      counted over the page
     * @param int                       $block     a paragraph, counted over the page
     * @param bool                      $continues whether the next word is the rest of this one
     * @param int|null                  $match     the find that the word is a part of, counted from 1
     */
    public function __construct(
        public string $text,
        public array $box,
        public int $line,
        public int $block,
        public bool $continues = false,
        public ?int $match = null,
    ) {
    }
}

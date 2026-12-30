<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

/**
 * The words of a page that a member highlighted. The text is kept beside the boxes, so that it stays
 * known when a file with other pages takes the place of the one that was marked.
 */
final readonly class Passage
{
    /** In characters. The limits hold for what a member sends. */
    public const int MAX_LENGTH = 4000;

    public const int MAX_LINES = 200;

    /** @param list<array{int, int, int, int}> $lines the box of each line: left, top, right and bottom in ten-thousandths of the drawn page */
    public function __construct(
        public string $text,
        public MarkColor $color,
        public array $lines,
    ) {
    }
}

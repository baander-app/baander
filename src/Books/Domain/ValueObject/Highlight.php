<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

use App\Shared\Domain\ValueObject\MarkColor;

/** A passage that a member highlighted. */
final readonly class Highlight
{
    /**
     * @param string $passage its characters as places count them, by which it is found again
     * @param string $text    as a person reads it
     */
    public function __construct(
        public string $passage,
        public string $text,
        public MarkColor $color,
    ) {
    }

    public function length(): int
    {
        return mb_strlen($this->passage);
    }
}

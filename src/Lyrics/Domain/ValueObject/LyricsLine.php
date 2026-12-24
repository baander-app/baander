<?php

declare(strict_types=1);

namespace App\Lyrics\Domain\ValueObject;

/** One line of timed lyrics, from its start until the next line starts. */
final readonly class LyricsLine
{
    public function __construct(
        public int $startMilliseconds,
        public string $text,
    ) {
    }
}

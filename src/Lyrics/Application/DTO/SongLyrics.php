<?php

declare(strict_types=1);

namespace App\Lyrics\Application\DTO;

/** A song's lyrics as text and, when they are timed, line by line. */
final readonly class SongLyrics
{
    /** @param list<array{start: int, text: string}> $lines the timed lines with their start in milliseconds; none for untimed lyrics */
    public function __construct(
        public string $text,
        public array $lines,
    ) {
    }
}

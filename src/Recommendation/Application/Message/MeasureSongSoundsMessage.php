<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Message;

/** Measures songs for a while and queues the next turn of the round while songs wait. */
final readonly class MeasureSongSoundsMessage
{
    /**
     * @param bool        $automatic whether nobody asked for the round, so it ends when automatic recommendations are switched off
     * @param string|null $round     the round this turn belongs to; null starts one, unless one is running
     * @param string|null $after     the last song the round reached
     * @param int<0, max> $measured  the songs the round measured so far
     * @param int<0, max> $failures  the songs in a row, up to that place, that failed for no fault of their files
     */
    public function __construct(
        public bool $automatic,
        public ?string $round = null,
        public ?string $after = null,
        public int $measured = 0,
        public int $failures = 0,
    ) {
    }
}

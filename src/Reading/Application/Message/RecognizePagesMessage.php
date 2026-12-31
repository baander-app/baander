<?php

declare(strict_types=1);

namespace App\Reading\Application\Message;

/** Recognizes the words of one page and queues the next turn of the round while pages wait. */
final readonly class RecognizePagesMessage
{
    /**
     * @param bool        $automatic whether nobody asked for the round, so it ends when the recognition is switched off
     * @param string|null $round     the round this turn belongs to; null starts one, unless one is running
     * @param string|null $copy      the copy that the round is at
     * @param int<0, max> $failures  the pages in a row that failed for no fault of their own
     */
    public function __construct(
        public bool $automatic,
        public ?string $round = null,
        public ?string $copy = null,
        public int $failures = 0,
    ) {
    }
}

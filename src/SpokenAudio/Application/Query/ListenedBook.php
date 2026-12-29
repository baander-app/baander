<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** A book as a member sees it in a list. */
final readonly class ListenedBook
{
    public function __construct(
        public AudiobookSummary $summary,
        public ListeningState $listening,
    ) {}
}

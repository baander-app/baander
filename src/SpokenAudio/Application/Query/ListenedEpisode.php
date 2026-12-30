<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** An episode as a member sees it in a list. */
final readonly class ListenedEpisode
{
    /** @param bool $isNext whether it is offered because it follows the one that the member finished last */
    public function __construct(
        public EpisodeSummary $summary,
        public ListeningState $listening,
        public bool $isNext = false,
    ) {}
}

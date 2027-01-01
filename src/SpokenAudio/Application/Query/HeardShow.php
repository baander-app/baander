<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** A show as a member sees it. */
final readonly class HeardShow
{
    /** @param ?FollowedFeed $feed null for a show from a folder */
    public function __construct(
        public ShowSummary $summary,
        public ShowChoice $choice,
        public ?FollowedFeed $feed = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

/** An episode that an administrator should look at. */
final readonly class EpisodeReview
{
    public function __construct(
        public EpisodeDetail $episode,
        public EpisodeReviewReason $reason,
    ) {}
}

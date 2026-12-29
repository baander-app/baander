<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Command;

/** Deletes the generator's recommendations from or to songs that no longer exist. */
final readonly class DeleteGeneratedRecommendationsOfSongsCommand
{
    /** @param list<string> $songs */
    public function __construct(
        public array $songs,
    ) {
    }
}

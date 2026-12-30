<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\Chapter;

final readonly class ListenedEpisodeDetail
{
    /** @param list<Chapter> $chapters */
    public function __construct(
        public ListenedEpisode $episode,
        public array $chapters,
    ) {}
}

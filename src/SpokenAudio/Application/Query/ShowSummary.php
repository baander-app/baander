<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\EpisodeDate;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;

final readonly class ShowSummary
{
    /**
     * @param ShowFacts    $facts        the description and the feed are left out of lists
     * @param int          $episodeCount of those that are there
     * @param ?EpisodeDate $latest       of the newest of them
     */
    public function __construct(
        public string $publicId,
        public string $libraryPublicId,
        public ShowFacts $facts,
        public int $episodeCount,
        public ?EpisodeDate $latest,
        public ?string $coverPublicId,
    ) {}
}

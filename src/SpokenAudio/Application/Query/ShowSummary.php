<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\ShowFacts;

final readonly class ShowSummary
{
    /**
     * @param ShowFacts $facts        the description and the feed are left out of lists
     * @param int       $episodeCount of those that are there
     * @param ?string   $latestOn     the day of the newest of them, as `Y-m-d`
     */
    public function __construct(
        public string $publicId,
        public string $libraryPublicId,
        public ShowFacts $facts,
        public int $episodeCount,
        public ?string $latestOn,
        public ?string $coverPublicId,
    ) {}
}

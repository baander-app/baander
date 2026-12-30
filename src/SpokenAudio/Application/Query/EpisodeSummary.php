<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;

final readonly class EpisodeSummary
{
    /**
     * @param EpisodeFacts $facts         the description and the ID in the feed are left out of lists
     * @param int          $length        in milliseconds
     * @param ?string      $coverPublicId that of the show when the episode has none
     */
    public function __construct(
        public string $publicId,
        public string $libraryPublicId,
        public string $showPublicId,
        public string $showTitle,
        public EpisodeFacts $facts,
        public int $length,
        public ?string $coverPublicId,
    ) {}
}

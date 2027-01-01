<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;

final readonly class EpisodeSummary
{
    /**
     * @param EpisodeFacts $facts         the description and the ID in the feed are left out of lists
     * @param ?int         $length        in milliseconds; null while the file is not here and the feed does not say
     * @param bool         $hasFile       false while the server has to get the file before it plays
     * @param ?string      $coverPublicId that of the show when the episode has none
     */
    public function __construct(
        public string $publicId,
        public string $libraryPublicId,
        public string $showPublicId,
        public string $showTitle,
        public EpisodeFacts $facts,
        public ?int $length,
        public ?string $coverPublicId,
        public bool $hasFile,
    ) {}
}

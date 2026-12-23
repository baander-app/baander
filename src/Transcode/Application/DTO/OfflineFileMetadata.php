<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** What a download's file says about its title. */
final readonly class OfflineFileMetadata
{
    /**
     * @param ?string $date the title's year, or its release or air date
     * @param ?string $show the series an episode belongs to
     * @param ?string $cover the poster's JPEG, PNG or WebP file
     */
    public function __construct(
        public ?string $title = null,
        public ?string $date = null,
        public ?string $show = null,
        public ?int $seasonNumber = null,
        public ?int $episodeNumber = null,
        public ?string $cover = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A video or song a member can see, with what to show for it. */
final readonly class PlayableMedia
{
    /**
     * @param Uuid      $id        the video's or song's ID
     * @param ?string   $subtitle  the song's artist, or the series an episode belongs to
     * @param ?string   $artwork   for a song the public ID of its album, whose cover is its artwork;
     *                             for a video the URL of its movie's poster or its episode's still
     * @param ?PublicId $episodeId the episode a video plays as; null for a song, a movie or an extra
     */
    public function __construct(
        public Uuid $id,
        public PublicId $publicId,
        public string $title,
        public ?string $subtitle = null,
        public ?string $artwork = null,
        public ?PublicId $episodeId = null,
    ) {
    }
}

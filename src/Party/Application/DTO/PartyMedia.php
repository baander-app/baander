<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** A video or song a member can see, ready to queue, with what it shows. */
final readonly class PartyMedia
{
    /**
     * @param ?string   $subtitle  the song's artist, or the series an episode belongs to
     * @param ?string   $artwork   for a song the public ID of its album, for a video the URL of its poster or still
     * @param ?PublicId $episodeId the episode a video plays as
     */
    public function __construct(
        public MediaKind $kind,
        public Uuid $mediaId,
        public PublicId $publicId,
        public string $title,
        public ?string $subtitle = null,
        public ?string $artwork = null,
        public ?PublicId $episodeId = null,
    ) {
    }
}

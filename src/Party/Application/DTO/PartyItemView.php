<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\PublicId;

final readonly class PartyItemView
{
    /**
     * @param ?PublicId $mediaId  the video's or song's public ID; null once the media is gone
     * @param ?float    $duration the media's catalogue length in seconds; null when the catalogue holds none
     */
    public function __construct(
        public PublicId $publicId,
        public MediaKind $mediaKind,
        public ?PublicId $mediaId,
        public ItemState $state,
        public ?float $duration,
    ) {
    }
}

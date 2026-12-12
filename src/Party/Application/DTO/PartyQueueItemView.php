<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\PublicId;

/** An item of a party's queue as members see it, with what it showed when it was added. */
final readonly class PartyQueueItemView
{
    /**
     * @param ?PublicId $mediaId     the video's or song's public ID; null once the media is gone, which makes the item unavailable
     * @param ?string   $subtitle    the song's artist, or the series an episode belongs to
     * @param ?PublicId $addedBy     the adder's public ID; null once their account is gone
     * @param ?string   $addedByName the adder's name when they added the item
     */
    public function __construct(
        public PublicId $publicId,
        public MediaKind $mediaKind,
        public ?PublicId $mediaId,
        public ItemState $state,
        public string $title,
        public ?string $subtitle,
        public ?PublicId $addedBy,
        public ?string $addedByName,
    ) {
    }
}

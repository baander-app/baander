<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Shared\Domain\Model\PublicId;

/** What a party shows of one of its items to every member, whichever libraries they can see. */
final readonly class PartyItemDisplay
{
    /**
     * @param bool    $current         whether the party's timeline stands on the item
     * @param ?string $subtitle        the song's artist, or the series an episode belongs to
     * @param bool    $artworkServed   whether the party serves the item's artwork itself: a song's album cover or a video's imported artwork
     * @param ?string $artworkUrl      the provider URL of a video's poster or still the party does not serve; null otherwise
     */
    public function __construct(
        public PublicId $publicId,
        public MediaKind $mediaKind,
        public ItemState $state,
        public bool $current,
        public string $title,
        public ?string $subtitle,
        public bool $artworkServed,
        public ?string $artworkUrl,
    ) {
    }
}

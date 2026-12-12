<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * What a queue item showed when it was added: members who cannot see the item's library, and
 * the recap after its media or its adder's account is deleted, still show it.
 */
final readonly class PartyItemSnapshot
{
    /**
     * @param ?string $subtitle    the song's artist, or the series an episode belongs to
     * @param ?string $artwork     for a song the public ID of its album, whose cover is its artwork;
     *                             for a video the URL of its poster or still
     * @param ?string $addedByName the name of the member who added the item
     */
    public function __construct(
        public string $title,
        public ?string $subtitle = null,
        public ?string $artwork = null,
        public ?string $addedByName = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Playlist\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/**
 * What to change in a playlist; null leaves a value as it is. The songs that remain after
 * $removedPlaces are followed by $addedSongs, unless $songs replaces them all.
 */
final readonly class PlaylistChange
{
    /**
     * @param ?string     $description   an empty one removes the description
     * @param ?list<Uuid> $songs         takes the place of the songs that the member can read
     * @param list<int>   $removedPlaces counted from zero in the songs that the member can read
     * @param list<Uuid>  $addedSongs
     */
    public function __construct(
        public ?string $name = null,
        public ?string $description = null,
        public ?bool $isPublic = null,
        public ?array $songs = null,
        public array $removedPlaces = [],
        public array $addedSongs = [],
    ) {
    }

    public function changesSongs(): bool
    {
        return $this->songs !== null || $this->removedPlaces !== [] || $this->addedSongs !== [];
    }
}

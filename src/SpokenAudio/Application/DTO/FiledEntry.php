<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\ValueObject\FeedEntry;

/** An entry of a feed with the episode that it is. */
final readonly class FiledEntry
{
    /**
     * @param ?string $episode the ID of a stored one, null for a new one
     * @param int     $place   among the entries of the feed, which most list with the newest one first
     */
    public function __construct(
        public FeedEntry $entry,
        public ?string $episode,
        public int $place = 0,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\SpokenAudio\Domain\ValueObject\FeedEntry;

/** An entry of a feed with the episode that it is. */
final readonly class FiledEntry
{
    /** @param ?string $episode the ID of a stored one, null for a new one */
    public function __construct(
        public FeedEntry $entry,
        public ?string $episode,
    ) {}
}

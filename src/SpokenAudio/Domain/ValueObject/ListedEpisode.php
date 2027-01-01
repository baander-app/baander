<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** A stored episode by what tells that an entry of its feed is this one. */
final readonly class ListedEpisode
{
    /** @param string $key what {@see FeedEntry::key()} gave when the feed was read last */
    public function __construct(
        public string $id,
        public string $key,
        #[\SensitiveParameter]
        public string $address,
        public string $title,
        public string $day,
    ) {}
}

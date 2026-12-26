<?php

declare(strict_types=1);

namespace App\Playlist\Domain\ReadModel;

/** The cover of an album whose songs are in a playlist. */
final readonly class PlaylistCover
{
    public function __construct(
        public string $imagePublicId,
        public ?string $blurhash,
    ) {
    }
}

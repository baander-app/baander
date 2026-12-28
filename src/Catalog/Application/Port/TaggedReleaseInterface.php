<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use DateTimeImmutable;

/** Reads which MusicBrainz release an album's files name in their tags, as Picard and beets write it. */
interface TaggedReleaseInterface
{
    /**
     * @param list<Song>             $songs         the album's songs, sorted by disc and track
     * @param DateTimeImmutable|null $modifiedSince leaves out files last modified before this time
     *
     * @return string|null the release's MusicBrainz ID; null when the files name none, name different
     *                     releases or cannot be read
     */
    public function releaseIdOf(Album $album, array $songs, ?DateTimeImmutable $modifiedSince = null): ?string;
}

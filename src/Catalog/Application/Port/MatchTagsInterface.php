<?php

declare(strict_types=1);

namespace App\Catalog\Application\Port;

use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseTags;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Song;
use DateTimeImmutable;

/** Reads what music files say in their tags of the MusicBrainz release and recording they come from, as Picard and beets write it. */
interface MatchTagsInterface
{
    /**
     * What the album's files name their release by. A value is missing when the files hold none, hold
     * different ones or cannot be read.
     *
     * @param list<Song>             $songs         the album's songs, sorted by disc and track
     * @param DateTimeImmutable|null $modifiedSince leaves out files last modified before this time
     */
    public function ofAlbum(Album $album, array $songs, ?DateTimeImmutable $modifiedSince = null): ReleaseTags;

    /** @return string|null the MusicBrainz ID of the recording that the song's file names; null when it names none or cannot be read */
    public function recordingIdOf(Song $song): ?string;
}

<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Port;

use App\Recommendation\Application\DTO\SongToMeasure;

/** The measured sound of each song, with the file and the version of the measure it stands for. */
interface SongSoundStoreInterface
{
    /**
     * The songs that no measurement of this version stands for: new songs, changed files, songs
     * measured with another version, and songs put off whose time has come.
     *
     * @param string|null $after the last song of the page before; null for the first page
     *
     * @return list<SongToMeasure> in the order of their IDs
     */
    public function waiting(int $version, ?string $after, int $limit): array;

    /**
     * Keeps what a song's file gave, unless the song is gone.
     *
     * @param list<float>|null $sound null when the file holds no audio that can be measured
     */
    public function keep(SongToMeasure $song, int $version, ?array $sound): void;

    /** Lets a song wait a day after a failure that is not in its file, so it does not hold up the songs behind it. */
    public function putOff(SongToMeasure $song, int $version): void;
}

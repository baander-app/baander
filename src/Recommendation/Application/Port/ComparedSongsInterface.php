<?php

declare(strict_types=1);

namespace App\Recommendation\Application\Port;

use DateTimeImmutable;

/** What a generation run compares: every song, by ID, without loading the songs themselves. */
interface ComparedSongsInterface
{
    /** @return list<string> */
    public function all(): array;

    /** @return list<string> the songs whose data changed or whose sound was measured after the given time */
    public function changedSince(DateTimeImmutable $since): array;

    /**
     * The songs that have a genre, or a sound of this version, and no suggestion of the generator for
     * it. Genres that come from MusicBrainz or an administrator do not change the song.
     *
     * @return list<string>
     */
    public function unrelated(int $version): array;

    /** @return list<string> the songs whose plays were recorded after the given time, whenever they were played */
    public function playedSince(DateTimeImmutable $since): array;

    /**
     * @param list<string> $songs
     *
     * @return list<string> the songs for which the generator suggests one of the given songs
     */
    public function suggesting(array $songs): array;

    /** @return list<string> the songs that the generator's recommendations name and that no longer exist */
    public function missing(): array;

    /** @return iterable<string, list<string>> the genres of each song that has any */
    public function genres(): iterable;

    /** @return iterable<string, array{album: string, sound: list<float>}> the songs measured with this version */
    public function sounds(int $version): iterable;
}

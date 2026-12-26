<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Activity\Application\Port\MemberPlaysReadInterface;
use App\Activity\Application\Port\RatingKind;
use App\Activity\Application\Port\RatingPortInterface;
use App\Catalog\Application\Dto\SubsonicAlbum;
use App\Catalog\Application\Dto\SubsonicArtist;
use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Dto\SubsonicSong;
use App\Catalog\Application\Port\SubsonicCatalogReadInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** Writes catalog items as Subsonic entries with the member's own stars, ratings and plays on them. */
final readonly class SubsonicEntryWriter
{
    public function __construct(
        private SubsonicCatalogReadInterface $catalog,
        private LovePortInterface $loves,
        private RatingPortInterface $ratings,
        private MemberPlaysReadInterface $plays,
    ) {
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<array<string, mixed>>
     */
    public function songs(array $ids, SubsonicMember $member): array
    {
        return $this->songsById($ids, $member) |> array_values(...);
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return array<string, array<string, mixed>> the songs the member can see by their internal ID, in the order of $ids
     */
    public function songsById(array $ids, SubsonicMember $member): array
    {
        $songs = $this->catalog->songs($ids, $member->scope);
        $starred = $this->starredAt($member, LoveKind::Song, $songs);
        $ratings = $this->ratings->ratings($member->id, RatingKind::Song, self::ids($songs));
        $plays = $this->plays->ofSongs($member->id, self::ids($songs));

        $entries = [];
        foreach ($songs as $song) {
            $id = $song->id->toString();
            $entries[$id] = SubsonicEntryMapper::song($song, $starred[$id] ?? null, $ratings[$id] ?? null, $plays[$id] ?? null);
        }

        return $entries;
    }

    /**
     * @param list<SubsonicAlbum> $albums
     *
     * @return list<array<string, mixed>>
     */
    public function albums(array $albums, SubsonicMember $member, bool $directories = false): array
    {
        $starred = $this->starredAt($member, LoveKind::Album, $albums);
        $ratings = $this->ratings->ratings($member->id, RatingKind::Album, self::ids($albums));
        $plays = $this->plays->ofAlbums($member->id, self::ids($albums));
        $entry = $directories ? SubsonicEntryMapper::albumDirectory(...) : SubsonicEntryMapper::album(...);

        return array_map(static fn (SubsonicAlbum $album): array => $entry(
            $album,
            $starred[$album->id->toString()] ?? null,
            $ratings[$album->id->toString()] ?? null,
            $plays[$album->id->toString()] ?? null,
        ), $albums);
    }

    /**
     * @param list<SubsonicArtist> $artists
     *
     * @return list<array<string, mixed>>
     */
    public function artists(array $artists, SubsonicMember $member, bool $directories = false): array
    {
        $starred = $this->starredAt($member, LoveKind::Artist, $artists);
        $ratings = $this->ratings->ratings($member->id, RatingKind::Artist, self::ids($artists));
        $entry = $directories ? SubsonicEntryMapper::artistDirectory(...) : SubsonicEntryMapper::artist(...);

        return array_map(
            static fn (SubsonicArtist $artist): array => $entry($artist, $starred[$artist->id->toString()] ?? null, $ratings[$artist->id->toString()] ?? null),
            $artists,
        );
    }

    /**
     * @param list<SubsonicSong|SubsonicAlbum|SubsonicArtist> $items
     *
     * @return array<string, DateTimeImmutable> by item ID
     */
    private function starredAt(SubsonicMember $member, LoveKind $kind, array $items): array
    {
        return $this->loves->lovedAt($member->id, $kind, self::ids($items));
    }

    /**
     * @param list<SubsonicSong|SubsonicAlbum|SubsonicArtist> $items
     *
     * @return list<Uuid>
     */
    private static function ids(array $items): array
    {
        return array_map(static fn (SubsonicSong|SubsonicAlbum|SubsonicArtist $item): Uuid => $item->id, $items);
    }
}

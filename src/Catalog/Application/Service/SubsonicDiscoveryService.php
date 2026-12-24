<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Activity\Application\Port\MemberPlaysReadInterface;
use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Dto\SubsonicSong;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Application\Port\SubsonicCatalogReadInterface;
use App\Catalog\Application\Port\SubsonicFilter;
use App\Catalog\Domain\Model\Artist;
use App\Recommendation\Application\Port\SimilarMusicReadInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * What Subsonic clients show around an album or artist: notes, top songs and similar music. The
 * protocol takes these from Last.fm; here they are the catalog's own metadata, the member's plays
 * and the server's recommendations.
 */
final readonly class SubsonicDiscoveryService
{
    /** How many songs of an artist similar music is looked up for. */
    private const int SEED_SONGS = 200;

    public function __construct(
        private SubsonicCatalogReadInterface $catalog,
        private SongPortInterface $songs,
        private AlbumPortInterface $albums,
        private ArtistPortInterface $artists,
        private MemberPlaysReadInterface $plays,
        private SimilarMusicReadInterface $similar,
        private SubsonicEntryWriter $entries,
    ) {
    }

    /** @return array<string, string>|null the notes of an album, also asked for by one of its songs */
    public function albumInfo(PublicId $id, SubsonicMember $member): ?array
    {
        $songAlbum = $this->songs->findVisibleByPublicId($id, $member->scope)?->getAlbumId();
        $album = $songAlbum === null
            ? $this->albums->findVisibleByPublicId($id, $member->scope)
            : $this->albums->findVisibleByUuid($songAlbum, $member->scope);

        return $album === null ? null : [
            'notes' => $album->getAnnotation() ?? '',
            ...self::musicBrainz($album->getReleaseMbid()),
        ];
    }

    /**
     * @param bool $directories whether the similar artists are written as directories, as the older call does
     *
     * @return array<string, mixed>|null the biography of an artist, also asked for by an album or song of theirs
     */
    public function artistInfo(PublicId $id, int $count, SubsonicMember $member, bool $directories = false): ?array
    {
        $artist = $this->artistBehind($id, $member);
        if ($artist === null) {
            return null;
        }
        $similar = $count === 0 ? [] : $this->similar->artistsLike($artist->getId(), $member->id, $member->scope, $count);

        return [
            ...(($artist->getBiography() ?? '') === '' ? [] : ['biography' => $artist->getBiography()]),
            ...self::musicBrainz($artist->getMbid()),
            'similarArtist' => $this->entries->artists($this->catalog->artists($similar, $member->scope), $member, $directories),
        ];
    }

    /** @return list<array<string, mixed>>|null the artist's songs that the member played, the most played first */
    public function topSongs(PublicId|string $artist, int $count, SubsonicMember $member): ?array
    {
        if ($artist instanceof PublicId) {
            $id = $this->artists->findVisibleByPublicId($artist, $member->scope)?->getId();
            if ($id === null) {
                return null;
            }
        } else {
            $id = $this->catalog->artistNamed($artist, $member->scope);
        }

        return $id === null ? [] : $this->entries->songs(
            $this->plays->playedSongsOf($id, $member->id, $member->scope, $count),
            $member,
        );
    }

    /**
     * Songs to go on with after a song, an album or an artist: the recommended ones first, then,
     * while there are too few, others by the same artist or of the same genre in random order.
     *
     * @return list<array<string, mixed>>|null
     */
    public function similarSongs(PublicId $id, int $count, SubsonicMember $member): ?array
    {
        $song = $this->songs->findVisibleByPublicId($id, $member->scope)?->getId();
        $artist = $this->artistBehind($id, $member)?->getId();
        $seeds = $song === null ? $this->songsBehind($id, $artist, $member) : [$song];
        if ($seeds === []) {
            return $artist === null ? null : [];
        }
        $found = $this->similar->songsLike($seeds, $member->id, $member->scope, $count);
        if (count($found) < $count) {
            $genre = $this->mainGenre($seeds, $member);
            $others = [
                ...($artist === null ? [] : $this->catalog->randomSongIds(new SubsonicFilter(artist: $artist), $member->scope, $count)),
                ...($genre === null ? [] : $this->catalog->randomSongIds(new SubsonicFilter(genre: $genre), $member->scope, $count)),
            ];
            shuffle($others);
            array_push($found, ...$others);
        }
        $listed = $song === null ? [] : [$song->toString() => true];
        $list = [];
        foreach ($found as $candidate) {
            if (!isset($listed[$candidate->toString()])) {
                $listed[$candidate->toString()] = true;
                $list[] = $candidate;
            }
        }

        return $this->entries->songs(array_slice($list, 0, $count), $member);
    }

    /** The artist themselves, or the first primary artist of the album or song. */
    private function artistBehind(PublicId $id, SubsonicMember $member): ?Artist
    {
        $artist = $this->artists->findVisibleByPublicId($id, $member->scope);
        if ($artist !== null) {
            return $artist;
        }
        $song = $this->songs->findVisibleByPublicId($id, $member->scope)?->getId();
        $album = $this->albums->findVisibleByPublicId($id, $member->scope)?->getId();
        $credited = match (true) {
            $song !== null => $this->catalog->songs([$song], $member->scope),
            $album !== null => $this->catalog->albums([$album], $member->scope),
            default => [],
        };
        $first = $credited[0]->artists[0]['id'] ?? null;

        return $first === null ? null : $this->artists->findVisibleByPublicId(PublicId::fromString($first), $member->scope);
    }

    /** @return list<Uuid> */
    private function songsBehind(PublicId $id, ?Uuid $artist, SubsonicMember $member): array
    {
        $album = $this->albums->findVisibleByPublicId($id, $member->scope)?->getId();

        return match (true) {
            $album !== null => $this->catalog->songIdsOfAlbum($album, $member->scope),
            $artist !== null => $this->catalog->songIds(new SubsonicFilter(artist: $artist), $member->scope, 0, self::SEED_SONGS),
            default => [],
        };
    }

    /** @param non-empty-list<Uuid> $songs */
    private function mainGenre(array $songs, SubsonicMember $member): ?string
    {
        $genres = array_merge(...array_map(
            static fn (SubsonicSong $song): array => $song->genres,
            $this->catalog->songs($songs, $member->scope),
        ));
        $counts = array_count_values($genres);
        arsort($counts);

        return array_key_first($counts) === null ? null : (string) array_key_first($counts);
    }

    /** @return array<string, string> */
    private static function musicBrainz(?string $id): array
    {
        return $id === null ? [] : ['musicBrainzId' => $id];
    }
}

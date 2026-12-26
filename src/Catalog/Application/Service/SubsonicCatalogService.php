<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Activity\Application\Port\MemberPlaysOrder;
use App\Activity\Application\Port\MemberPlaysReadInterface;
use App\Activity\Application\Port\PlaybackActivityRecorderInterface;
use App\Activity\Application\Port\RatingPortInterface;
use App\Auth\Application\DTO\SubsonicAccount;
use App\Catalog\Application\Dto\SubsonicAlbum;
use App\Catalog\Application\Dto\SubsonicArtist;
use App\Catalog\Application\Dto\SubsonicMember;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Port\MemberRatingInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Application\Port\SubsonicAlbumOrder;
use App\Catalog\Application\Port\SubsonicCatalogReadInterface;
use App\Catalog\Application\Port\SubsonicFilter;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Artist;
use App\Catalog\Domain\Model\Song;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Lyrics\Application\DTO\SongLyrics;
use App\Lyrics\Application\Port\SongLyricsReadInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Read model and small write actions behind the Subsonic-compatible API. Subsonic IDs are the
 * public IDs of the catalog items; every read takes the signed-in member's library scope, so the
 * adapter cannot expose media that the account has no grant for.
 */
final readonly class SubsonicCatalogService
{
    public const string IGNORED_ARTICLES = 'The El La Los Las Le Les';

    /** The one music folder, which holds every library the member can read. */
    public const int MUSIC_FOLDER_ID = 1;

    private const int LOVE_PAGE_SIZE = 1000;

    public function __construct(
        private SubsonicCatalogReadInterface $catalog,
        private SongPortInterface $songs,
        private AlbumPortInterface $albums,
        private ArtistPortInterface $artists,
        private MemberLoveInterface $loves,
        private LovePortInterface $loveTimes,
        private MemberRatingInterface $memberRating,
        private RatingPortInterface $ratings,
        private MemberPlaysReadInterface $plays,
        private SubsonicEntryWriter $entries,
        private LibraryReadScopeProviderInterface $scopes,
        private PlaybackActivityRecorderInterface $activity,
        private SongLyricsReadInterface $lyrics,
        private ImagePortInterface $images,
    ) {
    }

    public function member(SubsonicAccount $account): SubsonicMember
    {
        return new SubsonicMember($account->userId, $account->email, $this->scopes->forUser($account->userId));
    }

    /** @return array<string, mixed> */
    public function folders(): array
    {
        return ['musicFolder' => [['id' => self::MUSIC_FOLDER_ID, 'name' => 'Music']]];
    }

    /** @return array<string, mixed> */
    public function scanStatus(SubsonicMember $member): array
    {
        $collection = $this->catalog->collection($member->scope);

        return ['scanning' => $collection->scanning, 'count' => $collection->songCount];
    }

    /** @return array<string, mixed> */
    public function artists(SubsonicMember $member): array
    {
        $artists = $this->catalog->albumArtists($member->scope);

        return [
            'ignoredArticles' => self::IGNORED_ARTICLES,
            'index' => self::index($artists, $this->entries->artists($artists, $member)),
        ];
    }

    /** @return array<string, mixed> */
    public function indexes(SubsonicMember $member): array
    {
        $artists = $this->catalog->albumArtists($member->scope);
        $changes = [
            $this->catalog->collection($member->scope)->changedAt ?? new DateTimeImmutable('@0'),
            ...array_map(static fn (SubsonicArtist $artist): DateTimeImmutable => $artist->updatedAt, $artists),
        ];

        return [
            'lastModified' => (int) max($changes)->format('Uv'),
            'ignoredArticles' => self::IGNORED_ARTICLES,
            'index' => self::index($artists, $this->entries->artists($artists, $member, directories: true)),
        ];
    }

    /** @return array<string, mixed>|null */
    public function artist(PublicId $publicId, SubsonicMember $member): ?array
    {
        $artist = $this->findArtist($publicId, $member);
        if ($artist === null) {
            return null;
        }

        return [
            ...$this->entries->artists([$artist], $member)[0],
            'album' => $this->entries->albums($this->albumsOf($artist, $member), $member),
        ];
    }

    /** @return array<string, mixed>|null */
    public function album(PublicId $publicId, SubsonicMember $member): ?array
    {
        $album = $this->findAlbum($publicId, $member);
        if ($album === null) {
            return null;
        }

        return [
            ...$this->entries->albums([$album], $member)[0],
            'song' => $this->entries->songs($this->catalog->songIdsOfAlbum($album->id, $member->scope), $member),
        ];
    }

    /** @return array<string, mixed>|null */
    public function song(PublicId $publicId, SubsonicMember $member): ?array
    {
        $song = $this->songs->findVisibleByPublicId($publicId, $member->scope);

        return $song === null ? null : ($this->entries->songs([$song->getId()], $member)[0] ?? null);
    }

    /** @return array<string, mixed>|null an album with its songs, or an artist with their albums, as a directory */
    public function musicDirectory(PublicId $publicId, SubsonicMember $member): ?array
    {
        $album = $this->findAlbum($publicId, $member);
        if ($album !== null) {
            $entry = $this->entries->albums([$album], $member, directories: true)[0];

            return [
                ...array_intersect_key($entry, array_flip(['id', 'parent', 'starred', 'userRating', 'playCount'])),
                'name' => $album->title,
                'child' => $this->entries->songs($this->catalog->songIdsOfAlbum($album->id, $member->scope), $member),
            ];
        }
        $artist = $this->findArtist($publicId, $member);
        if ($artist === null) {
            return null;
        }

        return [
            ...$this->entries->artists([$artist], $member, directories: true)[0],
            'child' => $this->entries->albums($this->albumsOf($artist, $member), $member, directories: true),
        ];
    }

    /**
     * @param string $type       one of the protocol's list types
     * @param bool   $directories whether albums are written as directories, as the older list does
     *
     * @return list<array<string, mixed>>
     */
    public function albumList(
        string $type,
        int $size,
        int $offset,
        SubsonicMember $member,
        ?int $fromYear = null,
        ?int $toYear = null,
        ?string $genre = null,
        bool $directories = false,
    ): array {
        $ids = match ($type) {
            // Drawn anew for each page, but the pages end with the collection: clients read on until one is empty.
            'random' => $this->albumIds(new SubsonicFilter(), SubsonicAlbumOrder::Random, $member, $offset, $size),
            'newest' => $this->albumIds(new SubsonicFilter(), SubsonicAlbumOrder::Newest, $member, $offset, $size),
            'frequent' => $this->plays->playedAlbums($member->id, MemberPlaysOrder::MostPlayed, $member->scope, $offset, $size),
            'recent' => $this->plays->playedAlbums($member->id, MemberPlaysOrder::LastPlayed, $member->scope, $offset, $size),
            'alphabeticalByName' => $this->albumIds(new SubsonicFilter(), SubsonicAlbumOrder::Title, $member, $offset, $size),
            'alphabeticalByArtist' => $this->albumIds(new SubsonicFilter(), SubsonicAlbumOrder::Artist, $member, $offset, $size),
            'byYear' => $this->albumIds(
                new SubsonicFilter(
                    fromYear: min($fromYear ?? throw self::missing('fromYear'), $toYear ?? throw self::missing('toYear')),
                    toYear: max($fromYear, $toYear),
                ),
                $fromYear > $toYear ? SubsonicAlbumOrder::YearDescending : SubsonicAlbumOrder::Year,
                $member,
                $offset,
                $size,
            ),
            'byGenre' => $this->albumIds(
                new SubsonicFilter(genre: $genre ?? throw self::missing('genre')),
                SubsonicAlbumOrder::Title,
                $member,
                $offset,
                $size,
            ),
            'starred' => $this->lovedIds($member, LoveKind::Album),
            // By the member's own ratings: an average would tell a small household what the others rated.
            'highest' => $this->ratings->bestAlbums($member->id, $member->scope, $offset, $size),
            default => throw new InvalidInputException(sprintf('Unsupported album list type "%s".', $type)),
        };

        $albums = $this->catalog->albums($ids, $member->scope);

        return $this->entries->albums($type === 'starred' ? array_slice($albums, $offset, $size) : $albums, $member, $directories);
    }

    /** @return list<array<string, mixed>> */
    public function randomSongs(int $size, SubsonicMember $member, ?int $fromYear = null, ?int $toYear = null, ?string $genre = null): array
    {
        $filter = new SubsonicFilter($fromYear, $toYear, $genre);

        return $this->entries->songs($this->catalog->randomSongIds($filter, $member->scope, $size), $member);
    }

    /** @return list<array<string, mixed>> */
    public function songsByGenre(string $genre, int $count, int $offset, SubsonicMember $member): array
    {
        $ids = $this->catalog->songIds(new SubsonicFilter(genre: $genre), $member->scope, $offset, $count);

        return $this->entries->songs($ids, $member);
    }

    /**
     * Finds artists, albums and songs. An empty query, also written as `""` or `*`, lists all of them
     * in an order that stays the same from page to page: clients that keep a copy of the catalog
     * read it this way.
     *
     * @param bool $directories whether artists and albums are written as directories, as the older search does
     *
     * @return array<string, mixed>
     */
    public function search(
        string $query,
        SubsonicPage $artists,
        SubsonicPage $albums,
        SubsonicPage $songs,
        SubsonicMember $member,
        bool $directories = false,
    ): array {
        $query = trim($query);
        if (in_array($query, ['', '""', '*'], true)) {
            $foundArtists = $this->catalog->albumArtists($member->scope, $artists->offset, $artists->size);
            $albumIds = $this->albumIds(new SubsonicFilter(), SubsonicAlbumOrder::Title, $member, $albums->offset, $albums->size);
            $songIds = $this->catalog->songIds(new SubsonicFilter(), $member->scope, $songs->offset, $songs->size);
        } else {
            $foundArtists = $artists->size === 0 ? [] : $this->catalog->artists(array_map(
                static fn (Artist $artist): Uuid => $artist->getId(),
                $this->artists->searchVisible(SearchOptions::create($query, $artists->size, $artists->offset), $member->scope)->getItems(),
            ), $member->scope);
            $albumIds = $albums->size === 0 ? [] : array_map(
                static fn (Album $album): Uuid => $album->getId(),
                $this->albums->searchVisible(SearchOptions::create($query, $albums->size, $albums->offset), $member->scope)->getItems(),
            );
            $songIds = $songs->size === 0 ? [] : array_map(
                static fn (Song $song): Uuid => $song->getId(),
                $this->songs->searchVisible(SearchOptions::create($query, $songs->size, $songs->offset), $member->scope)->getItems(),
            );
        }

        return [
            'artist' => $this->entries->artists($foundArtists, $member, $directories),
            'album' => $this->entries->albums($this->catalog->albums($albumIds, $member->scope), $member, $directories),
            'song' => $this->entries->songs($songIds, $member),
        ];
    }

    /**
     * @param bool $directories whether artists and albums are written as directories, as the older list does
     *
     * @return array<string, mixed>
     */
    public function starred(SubsonicMember $member, bool $directories = false): array
    {
        return [
            'artist' => $this->entries->artists(
                $this->catalog->artists($this->lovedIds($member, LoveKind::Artist), $member->scope),
                $member,
                $directories,
            ),
            'album' => $this->entries->albums(
                $this->catalog->albums($this->lovedIds($member, LoveKind::Album), $member->scope),
                $member,
                $directories,
            ),
            'song' => $this->entries->songs($this->lovedIds($member, LoveKind::Song), $member),
        ];
    }

    /**
     * Stars or unstars songs, albums and artists. Nothing changes when one of them does not exist
     * for the member.
     *
     * @param non-empty-list<PublicId> $items
     */
    public function setStar(SubsonicMember $member, array $items, bool $starred): bool
    {
        $kinds = [];
        foreach ([
            [LoveKind::Song, $this->songs->findVisibleByPublicIds($items, $member->scope)],
            [LoveKind::Album, $this->albums->findVisibleByPublicIds($items, $member->scope)],
            [LoveKind::Artist, $this->artists->findVisibleByPublicIds($items, $member->scope)],
        ] as [$kind, $found]) {
            foreach ($found as $item) {
                $kinds[$item->getPublicId()->toString()] = $kind;
            }
        }
        if (array_any($items, static fn (PublicId $item): bool => !isset($kinds[$item->toString()]))) {
            return false;
        }
        try {
            foreach ($items as $item) {
                $this->loves->set($member->id, $kinds[$item->toString()], $member->scope, $item, $starred);
            }
        } catch (NotFoundException) {
            return false;
        }

        return true;
    }

    /**
     * Sets the member's rating of a song, album or artist.
     *
     * @param int<0, 5> $rating 0 removes it
     *
     * @throws NotFoundException   when the item does not exist for the member
     * @throws MemberGoneException when the member's account was deleted while the set waited for it
     */
    public function rate(SubsonicMember $member, PublicId $item, int $rating): void
    {
        $this->memberRating->rate($member->id, $member->scope, $item, $rating);
    }

    /** @return list<array{value: string, songCount: int, albumCount: int}> */
    public function genres(SubsonicMember $member): array
    {
        return array_map(static fn (array $genre): array => [
            'value' => $genre['name'],
            'songCount' => $genre['songCount'],
            'albumCount' => $genre['albumCount'],
        ], $this->catalog->genres($member->scope));
    }

    /** @return array{path: string, contentType: string}|null */
    public function coverArtFile(PublicId $id, SubsonicMember $member, ?string $preset): ?array
    {
        $imageId = $this->coverImageId($id, $member);
        $image = $imageId === null ? null : $this->images->findByUuid($imageId);
        $file = $image === null ? null : $this->images->deliveryFile($image, $preset);

        return $file === null ? null : ['path' => $file['path'], 'contentType' => $file['contentType']];
    }

    /**
     * Records finished plays. A song that does not exist for the member is passed over: a client
     * reports the plays it made offline together, and one that repeated them all after an error
     * would count the others twice.
     *
     * @param non-empty-list<array{song: PublicId, at: ?DateTimeImmutable}> $plays
     *
     * @return bool whether a play was recorded; false when none of the songs exists
     *
     * @throws MemberGoneException when the member's account was deleted meanwhile
     */
    public function scrobble(SubsonicMember $member, array $plays, string $client): bool
    {
        $songs = [];
        foreach ($this->songs->findVisibleByPublicIds(array_column($plays, 'song'), $member->scope) as $song) {
            $songs[$song->getPublicId()->toString()] = $song;
        }
        $recorded = false;
        foreach ($plays as ['song' => $id, 'at' => $playedAt]) {
            $song = $songs[$id->toString()] ?? null;
            if ($song === null) {
                continue;
            }
            try {
                $this->activity->recordSongPlay($member->id, $song->getId(), $song->getAlbumId(), $client, $playedAt);
                $recorded = true;
            } catch (NotFoundException) {
                // Deleted or merged after the lookup; the other plays still count.
            }
        }

        return $recorded;
    }

    /** @return array<string, mixed> the first lyrics of a song by that title; an empty text when there are none */
    public function lyrics(string $artist, string $title, SubsonicMember $member): array
    {
        if ($title === '') {
            return ['value' => ''];
        }
        foreach ($this->catalog->songIdsNamed($title, $artist, $member->scope) as $id) {
            $lyrics = $this->lyrics->lyricsOf($id);
            if ($lyrics === null) {
                continue;
            }
            $song = $this->entries->songs([$id], $member)[0] ?? [];

            return ['artist' => $song['artist'] ?? $artist, 'title' => $song['title'] ?? $title, 'value' => $lyrics->text];
        }

        return ['value' => ''];
    }

    /** @return list<array<string, mixed>>|null the song's lyrics line by line, or null when the song does not exist */
    public function structuredLyrics(PublicId $publicId, SubsonicMember $member): ?array
    {
        $id = $this->songs->findVisibleByPublicId($publicId, $member->scope)?->getId();
        if ($id === null) {
            return null;
        }
        $lyrics = $this->lyrics->lyricsOf($id);
        $song = $lyrics === null ? null : ($this->entries->songs([$id], $member)[0] ?? null);
        if ($lyrics === null || $song === null) {
            return [];
        }

        return [[
            'displayArtist' => $song['artist'],
            'displayTitle' => $song['title'],
            // ISO 639-2 for a language that is not known: neither LRC files nor LRCLIB name it.
            'lang' => 'und',
            'synced' => $lyrics->lines !== [],
            'line' => self::lyricsLines($lyrics),
        ]];
    }

    /** @return list<array{start?: int, value: string}> */
    private static function lyricsLines(SongLyrics $lyrics): array
    {
        if ($lyrics->lines !== []) {
            return array_map(static fn (array $line): array => ['start' => $line['start'], 'value' => $line['text']], $lyrics->lines);
        }

        return array_map(
            static fn (string $line): array => ['value' => $line],
            preg_split('/\r\n|\r|\n/', $lyrics->text) ?: [],
        );
    }

    private function coverImageId(PublicId $id, SubsonicMember $member): ?Uuid
    {
        $song = $this->songs->findVisibleByPublicId($id, $member->scope);
        if ($song !== null) {
            return $this->albums->findVisibleByUuid($song->getAlbumId(), $member->scope)?->getCoverImageId();
        }

        return ($this->albums->findVisibleByPublicId($id, $member->scope)
            ?? $this->artists->findVisibleByPublicId($id, $member->scope))?->getCoverImageId();
    }

    private function findAlbum(PublicId $publicId, SubsonicMember $member): ?SubsonicAlbum
    {
        $album = $this->albums->findVisibleByPublicId($publicId, $member->scope);

        return $album === null ? null : ($this->catalog->albums([$album->getId()], $member->scope)[0] ?? null);
    }

    private function findArtist(PublicId $publicId, SubsonicMember $member): ?SubsonicArtist
    {
        $artist = $this->artists->findVisibleByPublicId($publicId, $member->scope);

        return $artist === null ? null : ($this->catalog->artists([$artist->getId()], $member->scope)[0] ?? null);
    }

    /** @return list<SubsonicAlbum> by year */
    private function albumsOf(SubsonicArtist $artist, SubsonicMember $member): array
    {
        $ids = $this->albumIds(new SubsonicFilter(artist: $artist->id), SubsonicAlbumOrder::Year, $member, 0, $artist->albumCount);

        return $this->catalog->albums($ids, $member->scope);
    }

    /** @return list<Uuid> */
    private function albumIds(SubsonicFilter $filter, SubsonicAlbumOrder $order, SubsonicMember $member, int $offset, int $size): array
    {
        return $this->catalog->albumIds($filter, $order, $member->scope, $offset, $size);
    }

    /** @return list<Uuid> everything of the kind that the member loves and can read, the newest love first */
    private function lovedIds(SubsonicMember $member, LoveKind $kind): array
    {
        $ids = [];
        do {
            $page = $this->loveTimes->page($member->id, $kind, count($ids), self::LOVE_PAGE_SIZE);
            array_push($ids, ...$page);
        } while (count($page) === self::LOVE_PAGE_SIZE);

        return $ids;
    }

    /**
     * Groups artists under the first letter of their name without its article, `#` for a name that
     * starts with anything else.
     *
     * @param list<SubsonicArtist>       $artists
     * @param list<array<string, mixed>> $entries the entry of each artist
     *
     * @return list<array{name: string, artist: list<array<string, mixed>>}>
     */
    private static function index(array $artists, array $entries): array
    {
        $names = array_map(static fn (SubsonicArtist $artist): string => self::withoutArticle($artist->name), $artists);
        asort($names, SORT_FLAG_CASE | SORT_NATURAL);
        $groups = [];
        foreach ($names as $place => $name) {
            $letter = mb_strtoupper(mb_substr($name, 0, 1));
            $groups[preg_match('/\A\p{L}/u', $letter) === 1 ? $letter : '#'][] = $entries[$place];
        }
        ksort($groups, SORT_STRING);

        return array_map(
            static fn (string $name, array $group): array => ['name' => $name, 'artist' => $group],
            array_keys($groups),
            array_values($groups),
        );
    }

    private static function withoutArticle(string $name): string
    {
        $articles = str_replace(' ', '|', self::IGNORED_ARTICLES);

        return (string) preg_replace("/\\A(?:$articles)\\s+(?=\\S)/iu", '', trim($name));
    }

    private static function missing(string $parameter): InvalidInputException
    {
        return new InvalidInputException('Required parameter is missing: ' . $parameter);
    }
}

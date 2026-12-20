<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\PlaybackActivityRecorderInterface;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\GenrePortInterface;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Artist;
use App\Catalog\Domain\Model\Song;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Read model and small write actions behind the Subsonic-compatible API. Subsonic IDs are the
 * public IDs of the catalog items; every read goes through the visible-read ports with the
 * authenticated account's library scope, so the adapter cannot expose another account's media.
 */
final readonly class SubsonicCatalogService
{
    public const string IGNORED_ARTICLES = 'The El La Los Las Le Les';

    public function __construct(
        private SongPortInterface $songs,
        private AlbumPortInterface $albums,
        private ArtistPortInterface $artists,
        private GenrePortInterface $genres,
        private MemberLoveInterface $loves,
        private LibraryReadScopeProviderInterface $scopes,
        private PlaybackActivityRecorderInterface $activity,
        private ImagePortInterface $images,
    ) {
    }

    public function scopeFor(Uuid $userId): LibraryReadScope
    {
        return $this->scopes->forUser($userId);
    }

    /** @return array<string, mixed> */
    public function folders(): array
    {
        return ['musicFolders' => ['musicFolder' => [['id' => 1, 'name' => 'Music']]]];
    }

    /** @return array<string, mixed> */
    public function artists(LibraryReadScope $scope): array
    {
        $artists = $this->allArtists($scope);
        $groups = [];
        foreach ($artists as $artist) {
            $groups[self::indexLetter($artist->getName())][] = $this->mapArtist($artist);
        }
        ksort($groups);
        $index = [];
        foreach ($groups as $name => $entries) {
            $index[] = ['name' => $name, 'artist' => $entries];
        }

        return ['ignoredArticles' => self::IGNORED_ARTICLES, 'index' => $index];
    }

    /** @return array<string, mixed> */
    public function indexes(LibraryReadScope $scope): array
    {
        return [
            'lastModified' => (string) time(),
            'ignoredArticles' => self::IGNORED_ARTICLES,
            'index' => $this->artists($scope)['index'],
        ];
    }

    /** @return array<string, mixed>|null */
    public function artist(PublicId $publicId, LibraryReadScope $scope): ?array
    {
        $artist = $this->artists->findVisibleByPublicId($publicId, $scope);
        if ($artist === null) {
            return null;
        }
        $albums = $this->albums->searchVisible(
            SearchOptions::create('', 1000, 0)->withFilters([[
                'field' => 'artistId',
                'operator' => '=',
                'value' => $publicId->toString(),
            ]])->withSort('title', 'asc'),
            $scope,
        )->getItems();
        $artistNames = $this->albumArtistNames($albums);

        $data = $this->mapArtist($artist);
        $data['album'] = array_map(
            fn (Album $album): array => $this->mapAlbum($album, $artistNames[$album->getId()->toString()] ?? []),
            $albums,
        );
        $data['albumCount'] = count($albums);

        return $data;
    }

    /** @return array<string, mixed>|null */
    public function album(PublicId $publicId, LibraryReadScope $scope): ?array
    {
        $album = $this->albums->findVisibleByPublicId($publicId, $scope);
        if ($album === null) {
            return null;
        }
        $result = $this->albums->findVisibleWithSongs($album->getId(), $scope);
        $songs = $result === null ? [] : $result[1];
        usort($songs, static fn (Song $a, Song $b): int => [$a->getDisc() ?? 1, $a->getTrack() ?? 0, $a->getTitle()]
            <=> [$b->getDisc() ?? 1, $b->getTrack() ?? 0, $b->getTitle()]);
        $artistNames = $this->artistNamesForAlbum($album, $scope);
        $data = $this->mapAlbum($album, $artistNames);
        $data['song'] = $this->mapSongs($songs, $scope);
        $data['songCount'] = count($songs);
        $data['duration'] = $this->durationOf($songs);

        return $data;
    }

    /** @return array<string, mixed>|null */
    public function song(PublicId $publicId, LibraryReadScope $scope): ?array
    {
        $song = $this->songs->findVisibleByPublicId($publicId, $scope);
        if ($song === null) {
            return null;
        }

        return $this->mapSongs([$song], $scope)[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function albumList(
        string $type,
        int $size,
        int $offset,
        LibraryReadScope $scope,
        ?Uuid $userId = null,
        int $fromYear = 0,
        int $toYear = 0,
        ?string $genre = null,
    ): array {
        $size = max(0, min($size, 500));
        $offset = max(0, $offset);
        if ($type === 'starred') {
            if ($userId === null) {
                return [];
            }
            $albums = $this->loves->loved(
                $userId,
                LoveKind::Album,
                $scope,
                SearchOptions::create('', $size, $offset),
            )->getItems();
            $names = $this->albumArtistNames($albums);

            return array_map(fn (Album $album): array => $this->mapAlbum($album, $names[$album->getId()->toString()] ?? []), $albums);
        }
        if ($type === 'byYear') {
            $all = $this->albums->searchVisible(
                SearchOptions::create('', 10000, 0)->withSort('year', 'asc'),
                $scope,
            )->getItems();
            $filtered = array_values(array_filter(
                $all,
                static fn (Album $album): bool => ($fromYear <= 0 || ($album->getYear() ?? 0) >= $fromYear)
                    && ($toYear <= 0 || ($album->getYear() ?? 0) <= $toYear),
            ));
            $albums = array_slice($filtered, $offset, $size);
            $names = $this->albumArtistNames($albums);

            return array_map(fn (Album $album): array => $this->mapAlbum($album, $names[$album->getId()->toString()] ?? []), $albums);
        }

        $options = SearchOptions::create('', $size, $offset);
        if ($type === 'alphabeticalByName') {
            $options = $options->withSort('title', 'asc');
        } elseif ($type === 'alphabeticalByArtist') {
            $options = $options->withSort('artist', 'asc');
        } elseif ($type === 'newest' || $type === 'recent') {
            $options = $options->withSort('added', 'desc');
        } elseif ($type === 'byGenre') {
            if ($genre === null || $genre === '') {
                return [];
            }
            $options = $options->withFilters([['field' => 'genre', 'operator' => '=', 'value' => $genre]])->withSort('title', 'asc');
        } elseif ($type === 'random') {
            $total = $this->albums->countVisible($scope);
            $maxOffset = max(0, $total - $size);
            $options = SearchOptions::create('', $size, $maxOffset > 0 ? random_int(0, $maxOffset) : 0)->withSort('title', 'asc');
        } elseif ($type === 'frequent') {
            return [];
        } else {
            throw new InvalidInputException(sprintf('Unsupported album list type "%s".', $type));
        }

        $albums = $this->albums->searchVisible($options, $scope)->getItems();
        $names = $this->albumArtistNames($albums);

        return array_map(fn (Album $album): array => $this->mapAlbum($album, $names[$album->getId()->toString()] ?? []), $albums);
    }

    /** @return list<array<string, mixed>> */
    public function randomSongs(int $size, LibraryReadScope $scope, ?string $genre = null): array
    {
        $size = max(0, min($size, 500));
        if ($size === 0) {
            return [];
        }
        $filters = $genre === null || $genre === '' ? [] : [['field' => 'genres', 'operator' => '=', 'value' => $genre]];
        $total = max(0, $this->songs->countVisible($scope));
        $offset = $total > $size ? random_int(0, $total - $size) : 0;
        $options = SearchOptions::create('', $size, $offset)->withFilters($filters)->withSort('title', 'asc');
        $songs = $this->songs->searchVisibleWithCursor($options, $scope)->getItems();

        return $this->mapSongs($songs, $scope);
    }

    /** @return list<array<string, mixed>> */
    public function songsForAlbum(PublicId $albumPublicId, LibraryReadScope $scope): array
    {
        $album = $this->albums->findVisibleByPublicId($albumPublicId, $scope);
        if ($album === null) {
            return [];
        }
        $result = $this->albums->findVisibleWithSongs($album->getId(), $scope);

        return $this->mapSongs($result === null ? [] : $result[1], $scope);
    }

    /** @return array<string, mixed> */
    public function search(
        string $query,
        int $artistCount,
        int $artistOffset,
        int $albumCount,
        int $albumOffset,
        int $songCount,
        int $songOffset,
        LibraryReadScope $scope,
    ): array {
        $artists = $this->artists->searchVisible(
            SearchOptions::create($query, max(0, min($artistCount, 500)), max(0, $artistOffset)),
            $scope,
        )->getItems();
        $albums = $this->albums->searchVisible(
            SearchOptions::create($query, max(0, min($albumCount, 500)), max(0, $albumOffset)),
            $scope,
        )->getItems();
        $songs = $query === '' ? [] : $this->songs->searchVisible(
            SearchOptions::create($query, max(0, min($songCount, 500)), max(0, $songOffset)),
            $scope,
        )->getItems();
        $artistNames = $this->albumArtistNames($albums);

        return [
            'artist' => array_map(fn (Artist $artist): array => $this->mapArtist($artist), $artists),
            'album' => array_map(fn (Album $album): array => $this->mapAlbum($album, $artistNames[$album->getId()->toString()] ?? []), $albums),
            'song' => $this->mapSongs($songs, $scope),
        ];
    }

    /** @return array<string, mixed> */
    public function starred(Uuid $userId, LibraryReadScope $scope): array
    {
        $options = SearchOptions::create('', 500, 0);
        $songs = $this->loves->loved($userId, LoveKind::Song, $scope, $options)->getItems();
        $albums = $this->loves->loved($userId, LoveKind::Album, $scope, $options)->getItems();
        $artists = $this->loves->loved($userId, LoveKind::Artist, $scope, $options)->getItems();
        $names = $this->albumArtistNames($albums);

        return [
            'artist' => array_map(fn (Artist $artist): array => $this->mapArtist($artist), $artists),
            'album' => array_map(fn (Album $album): array => $this->mapAlbum($album, $names[$album->getId()->toString()] ?? []), $albums),
            'song' => $this->mapSongs($songs, $scope),
        ];
    }

    /** @param list<string> $ids */
    public function setStar(Uuid $userId, LibraryReadScope $scope, array $ids, bool $starred): bool
    {
        $changed = false;
        foreach ($ids as $id) {
            if ($id === '') {
                continue;
            }
            try {
                $publicId = PublicId::fromString($id);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $song = $this->songs->findVisibleByPublicId($publicId, $scope);
            if ($song !== null) {
                $this->loves->set($userId, LoveKind::Song, $scope, $publicId, $starred);
                $changed = true;
                continue;
            }
            $album = $this->albums->findVisibleByPublicId($publicId, $scope);
            if ($album !== null) {
                $this->loves->set($userId, LoveKind::Album, $scope, $publicId, $starred);
                $changed = true;
                continue;
            }
            $artist = $this->artists->findVisibleByPublicId($publicId, $scope);
            if ($artist !== null) {
                $this->loves->set($userId, LoveKind::Artist, $scope, $publicId, $starred);
                $changed = true;
            }
        }

        return $changed;
    }

    /** @return array<string, mixed> */
    public function genres(LibraryReadScope $scope): array
    {
        $genres = $this->genres->findAllVisible($scope);

        return ['genre' => array_map(static fn ($genre): array => [
            'value' => $genre->getName(),
            'songCount' => 0,
            'albumCount' => 0,
        ], $genres)];
    }

    public function coverImageId(PublicId $id, LibraryReadScope $scope): ?Uuid
    {
        $song = $this->songs->findVisibleByPublicId($id, $scope);
        if ($song !== null) {
            $album = $this->albums->findVisibleByUuid($song->getAlbumId(), $scope);

            return $album?->getCoverImageId();
        }
        $album = $this->albums->findVisibleByPublicId($id, $scope);
        if ($album !== null) {
            return $album->getCoverImageId();
        }
        $artist = $this->artists->findVisibleByPublicId($id, $scope);

        return $artist?->getCoverImageId();
    }

    /** @return array{path: string, contentType: string}|null */
    public function coverArtFile(PublicId $id, LibraryReadScope $scope, ?string $preset): ?array
    {
        $imageId = $this->coverImageId($id, $scope);
        if ($imageId === null) {
            return null;
        }
        $image = $this->images->findByUuid($imageId);
        if ($image === null) {
            return null;
        }
        $file = $this->images->deliveryFile($image, $preset);

        return $file === null ? null : ['path' => $file['path'], 'contentType' => $file['contentType']];
    }

    public function scrobble(Uuid $userId, PublicId $songId, LibraryReadScope $scope, string $client): bool
    {
        $song = $this->songs->findVisibleByPublicId($songId, $scope);
        if ($song === null) {
            return false;
        }
        $this->activity->recordSongPlay($userId, $song->getId(), null, $client);

        return true;
    }

    /** @return array<string, mixed>|null */
    public function lyrics(string $artist, string $title, LibraryReadScope $scope): ?array
    {
        if ($title === '') {
            return null;
        }
        $candidates = $this->songs->searchVisible(SearchOptions::create($title, 20, 0), $scope)->getItems();
        foreach ($candidates as $song) {
            if (mb_strtolower($song->getTitle()) !== mb_strtolower($title) || $song->getLyrics() === null) {
                continue;
            }
            $names = $this->songs->getVisibleArtistNamesForSongs([$song->getId()], $scope);
            $name = $names[$song->getId()->toString()] ?? '';
            if ($artist !== '' && mb_strtolower($name) !== mb_strtolower($artist)) {
                continue;
            }

            return ['artist' => $name, 'title' => $song->getTitle(), 'value' => $song->getLyrics()];
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    public function musicDirectory(PublicId $id, LibraryReadScope $scope): ?array
    {
        $album = $this->album($id, $scope);
        if ($album === null) {
            return null;
        }
        $albumId = (string) $album['id'];

        return [
            'id' => $albumId,
            'name' => $album['name'],
            'child' => $album['song'] ?? [],
        ];
    }

    /**
     * @param list<Song> $songs
     * @return list<array<string, mixed>>
     */
    private function mapSongs(array $songs, LibraryReadScope $scope): array
    {
        if ($songs === []) {
            return [];
        }
        $songIds = array_map(static fn (Song $song): Uuid => $song->getId(), $songs);
        $albumUuids = array_map(static fn (Song $song): Uuid => $song->getAlbumId(), $songs);
        $albumUuids = array_values(array_unique($albumUuids));
        $artistNames = $this->songs->getVisibleArtistNamesForSongs($songIds, $scope);
        $albumRows = $this->songs->getVisibleAlbumTitlesAndLanguagesByIds($albumUuids, $scope);
        $albumTitles = [];
        foreach ($albumRows as $key => $row) {
            $albumTitles[(string) $key] = $row['title'];
        }

        return array_map(fn (Song $song): array => $this->mapSong(
            $song,
            $artistNames[$song->getId()->toString()] ?? null,
            $albumTitles[$song->getAlbumId()->toString()] ?? null,
        ), $songs);
    }

    /** @return array<string, mixed> */
    private function mapSong(Song $song, ?string $artistName, ?string $albumTitle): array
    {
        $extension = pathinfo($song->getPath(), PATHINFO_EXTENSION);
        $albumId = $song->getAlbumPublicId()?->toString() ?? $song->getAlbumId()->toString();
        $coverArt = $song->getAlbumPublicId()?->toString() ?? $song->getPublicId()->toString();

        return array_filter([
            'id' => $song->getPublicId()->toString(),
            'parent' => $albumId,
            'isDir' => false,
            'title' => $song->getTitle(),
            'album' => $albumTitle ?? '',
            'artist' => $artistName ?? '',
            'track' => $song->getTrack(),
            'discNumber' => $song->getDisc(),
            'year' => $song->getYear(),
            'coverArt' => $coverArt,
            'size' => $song->getSize(),
            'contentType' => $song->getMimeType(),
            'suffix' => $extension === '' ? null : mb_strtolower($extension),
            'duration' => (int) round($song->getLength() ?? 0),
            'bitRate' => $song->getBitrate() === null ? null : intdiv($song->getBitrate(), 1000),
            'isVideo' => false,
            'albumId' => $albumId,
            'type' => 'music',
            'created' => $song->getCreatedAt()->format(DATE_ATOM),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param list<array{name: string, role: string|null}> $artistNames
     * @return array<string, mixed>
     */
    private function mapAlbum(Album $album, array $artistNames): array
    {
        $names = array_map(static fn (array $artist): string => $artist['name'], $artistNames);
        $names = array_values(array_unique($names));

        return array_filter([
            'id' => $album->getPublicId()->toString(),
            'name' => $album->getTitle(),
            'artist' => implode(', ', $names),
            'coverArt' => $album->getCoverImageId() === null ? null : $album->getPublicId()->toString(),
            'year' => $album->getYear(),
            'created' => $album->getCreatedAt()->format(DATE_ATOM),
            'type' => 'music',
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    private function mapArtist(Artist $artist): array
    {
        return array_filter([
            'id' => $artist->getPublicId()->toString(),
            'name' => $artist->getName(),
            'coverArt' => $artist->getCoverImageId() === null ? null : $artist->getPublicId()->toString(),
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return list<Artist> */
    private function allArtists(LibraryReadScope $scope): array
    {
        return $this->artists->searchVisible(
            SearchOptions::create('', 10000, 0)->withSort('name', 'asc'),
            $scope,
        )->getItems();
    }

    /**
     * @param list<Album> $albums
     * @return array<string, list<array{name: string, role: string|null}>>
     */
    private function albumArtistNames(array $albums): array
    {
        if ($albums === []) {
            return [];
        }

        return $this->albums->getArtistNamesForAlbums(array_map(static fn (Album $album): Uuid => $album->getId(), $albums));
    }

    /** @return list<array{name: string, role: string|null}> */
    private function artistNamesForAlbum(Album $album, LibraryReadScope $scope): array
    {
        return $this->albums->getVisibleArtistNamesForAlbum($album->getId(), $scope);
    }

    /** @param list<Song> $songs */
    private function durationOf(array $songs): int
    {
        $duration = 0.0;
        foreach ($songs as $song) {
            $duration += $song->getLength() ?? 0.0;
        }

        return (int) round($duration);
    }

    private static function indexLetter(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '#';
        }
        $letter = mb_strtoupper(mb_substr($name, 0, 1));
        if (preg_match('/\A\p{L}\z/u', $letter) === 1) {
            return $letter;
        }

        return '#';
    }
}

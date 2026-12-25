<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Query;

use App\Catalog\Application\Dto\SubsonicAlbum;
use App\Catalog\Application\Dto\SubsonicArtist;
use App\Catalog\Application\Dto\SubsonicCollection;
use App\Catalog\Application\Dto\SubsonicSong;
use App\Catalog\Application\Port\SubsonicAlbumOrder;
use App\Catalog\Application\Port\SubsonicCatalogReadInterface;
use App\Catalog\Application\Port\SubsonicFilter;
use App\Catalog\Domain\ValueObject\ArtistRole;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Every statement joins `albums album`, whose library decides what the scope can read.
 *
 * @phpstan-import-type Credit from SubsonicSong
 * @phpstan-type SongRow array{id: string, public_id: string, title: string, album_id: string, album_public_id: string, album_title: string, album_has_cover: bool, artists: ?string, album_artists: ?string, genres: ?string, track: ?int, disc: ?int, year: ?int, size: int, mime_type: string, path: string, length: float|string|null, bitrate: ?int, sample_rate: ?int, channels: ?int, created_at: string}
 * @phpstan-type AlbumRow array{id: string, public_id: string, title: string, year: ?int, has_cover: bool, created_at: string, song_count: int, length: float|string, artists: ?string, genres: ?string}
 * @phpstan-type ArtistRow array{id: string, public_id: string, name: string, has_cover: bool, updated_at: string, album_count: int}
 */
final readonly class SubsonicCatalogReadQuery implements SubsonicCatalogReadInterface
{
    private const string ALBUM_CREDITS = <<<'SQL'
        (
            SELECT jsonb_agg(jsonb_build_object('id', artist.public_id, 'name', credit.credited_name) ORDER BY credit.credited_name, artist.id)
            FROM artist_album credit
            JOIN artists artist ON artist.id = credit.artist_id
            WHERE credit.album_id = album.id AND credit.role = :primary
        )
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    public function songs(array $ids, LibraryReadScope $scope): array
    {
        if ($ids === []) {
            return [];
        }
        $libraries = self::readable($scope);
        $albumCredits = self::ALBUM_CREDITS;
        /** @var list<SongRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT song.id, song.public_id, song.title, song.track, song.disc, COALESCE(song.year, album.year) AS year,
                       song.size, song.mime_type, song.path, song.length, song.bitrate, song.sample_rate, song.channels, song.created_at,
                       album.id AS album_id, album.public_id AS album_public_id, album.title AS album_title,
                       album.cover_image_id IS NOT NULL AS album_has_cover,
                       (
                           SELECT jsonb_agg(jsonb_build_object('id', artist.public_id, 'name', credit.credited_name) ORDER BY credit.credited_name, artist.id)
                           FROM artist_song credit
                           JOIN artists artist ON artist.id = credit.artist_id
                           WHERE credit.song_id = song.id AND credit.role = :primary
                       ) AS artists,
                       $albumCredits AS album_artists,
                       (
                           SELECT jsonb_agg(genre.name ORDER BY link.position NULLS LAST, genre.name)
                           FROM genre_song link
                           JOIN genres genre ON genre.id = link.genre_id
                           WHERE link.song_id = song.id
                       ) AS genres
                FROM songs song
                JOIN albums album ON album.id = song.album_id
                WHERE song.id IN (:ids) AND $libraries
                SQL,
            ['ids' => self::strings($ids), 'primary' => ArtistRole::Primary->value, ...self::libraries($scope)],
            ['ids' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING],
        );

        return self::inOrder($ids, array_map(self::song(...), $rows));
    }

    public function albums(array $ids, LibraryReadScope $scope): array
    {
        if ($ids === []) {
            return [];
        }
        $libraries = self::readable($scope);
        $albumCredits = self::ALBUM_CREDITS;
        /** @var list<AlbumRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT album.id, album.public_id, album.title, album.year, album.created_at,
                       album.cover_image_id IS NOT NULL AS has_cover,
                       tracks.song_count, tracks.length,
                       $albumCredits AS artists,
                       (
                           SELECT jsonb_agg(ranked.name ORDER BY ranked.songs DESC, ranked.name)
                           FROM (
                               SELECT genre.name, COUNT(*) AS songs
                               FROM songs song
                               JOIN genre_song link ON link.song_id = song.id
                               JOIN genres genre ON genre.id = link.genre_id
                               WHERE song.album_id = album.id
                               GROUP BY genre.name
                           ) ranked
                       ) AS genres
                FROM albums album
                CROSS JOIN LATERAL (
                    SELECT COUNT(*) AS song_count, COALESCE(SUM(song.length), 0) AS length
                    FROM songs song
                    WHERE song.album_id = album.id
                ) tracks
                WHERE album.id IN (:ids) AND $libraries
                SQL,
            ['ids' => self::strings($ids), 'primary' => ArtistRole::Primary->value, ...self::libraries($scope)],
            ['ids' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING],
        );

        return self::inOrder($ids, array_map(self::album(...), $rows));
    }

    public function artists(array $ids, LibraryReadScope $scope): array
    {
        if ($ids === []) {
            return [];
        }
        $libraries = self::readable($scope);
        /** @var list<ArtistRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT artist.id, artist.public_id, artist.name, artist.updated_at,
                       artist.cover_image_id IS NOT NULL AS has_cover, works.album_count
                FROM artists artist
                CROSS JOIN LATERAL (
                    SELECT COUNT(DISTINCT album.id) AS album_count
                    FROM artist_album credit
                    JOIN albums album ON album.id = credit.album_id
                    WHERE credit.artist_id = artist.id AND $libraries
                ) works
                WHERE artist.id IN (:ids)
                  AND (works.album_count > 0 OR EXISTS (
                      SELECT 1
                      FROM artist_song credit
                      JOIN songs song ON song.id = credit.song_id
                      JOIN albums album ON album.id = song.album_id
                      WHERE credit.artist_id = artist.id AND $libraries
                  ))
                SQL,
            ['ids' => self::strings($ids), ...self::libraries($scope)],
            ['ids' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING],
        );

        return self::inOrder($ids, array_map(self::artist(...), $rows));
    }

    public function albumArtists(LibraryReadScope $scope, int $offset = 0, ?int $limit = null): array
    {
        $libraries = self::readable($scope);
        /** @var list<ArtistRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT artist.id, artist.public_id, artist.name, artist.updated_at,
                       artist.cover_image_id IS NOT NULL AS has_cover, works.album_count
                FROM artists artist
                JOIN (
                    SELECT credit.artist_id, COUNT(DISTINCT album.id) AS album_count
                    FROM artist_album credit
                    JOIN albums album ON album.id = credit.album_id
                    WHERE $libraries
                    GROUP BY credit.artist_id
                ) works ON works.artist_id = artist.id
                ORDER BY LOWER(artist.name), artist.id
                LIMIT :limit OFFSET :offset
                SQL,
            ['limit' => $limit, 'offset' => $offset, ...self::libraries($scope)],
            [
                'limit' => ParameterType::INTEGER,
                'offset' => ParameterType::INTEGER,
                'libraries' => ArrayParameterType::STRING,
            ],
        );

        return array_map(self::artist(...), $rows);
    }

    public function artistNamed(string $name, LibraryReadScope $scope): ?Uuid
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT artist.id FROM artists artist WHERE LOWER(artist.name) = LOWER(:name) ORDER BY artist.id',
            ['name' => $name],
        );

        return ($this->artists(array_map(Uuid::fromString(...), $ids), $scope)[0] ?? null)?->id;
    }

    public function albumIds(SubsonicFilter $filter, SubsonicAlbumOrder $order, LibraryReadScope $scope, int $offset, int $limit): array
    {
        $order = match ($order) {
            SubsonicAlbumOrder::Newest => 'album.created_at DESC, album.id DESC',
            SubsonicAlbumOrder::Title => 'LOWER(album.title), album.id',
            SubsonicAlbumOrder::Artist => <<<'SQL'
                (
                    SELECT MIN(LOWER(credit.credited_name))
                    FROM artist_album credit
                    WHERE credit.album_id = album.id AND credit.role = :primary
                ) NULLS LAST, LOWER(album.title), album.id
                SQL,
            SubsonicAlbumOrder::Year => 'album.year NULLS LAST, LOWER(album.title), album.id',
            SubsonicAlbumOrder::YearDescending => 'album.year DESC NULLS LAST, LOWER(album.title), album.id',
            SubsonicAlbumOrder::Random => 'RANDOM()',
        };
        $conditions = [
            self::readable($scope),
            ...self::years($filter, 'album.year'),
            ...($filter->artist === null ? [] : ['EXISTS (SELECT 1 FROM artist_album credit WHERE credit.album_id = album.id AND credit.artist_id = :artist)']),
            ...($filter->genre === null ? [] : [<<<'SQL'
                EXISTS (
                    SELECT 1
                    FROM songs song
                    JOIN genre_song link ON link.song_id = song.id
                    JOIN genres genre ON genre.id = link.genre_id
                    WHERE song.album_id = album.id AND (LOWER(genre.name) = LOWER(:genre) OR genre.slug = LOWER(:genre))
                )
                SQL]),
        ];

        return $this->ids('SELECT album.id FROM albums album', $conditions, $order, $filter, $scope, $offset, $limit);
    }

    public function songIds(SubsonicFilter $filter, LibraryReadScope $scope, int $offset, int $limit): array
    {
        return $this->songIdsBy('song.id', $filter, $scope, $offset, $limit);
    }

    public function randomSongIds(SubsonicFilter $filter, LibraryReadScope $scope, int $limit): array
    {
        return $this->songIdsBy('RANDOM()', $filter, $scope, 0, $limit);
    }

    public function songIdsByPublicId(array $publicIds, LibraryReadScope $scope): array
    {
        if ($publicIds === []) {
            return [];
        }
        $libraries = self::readable($scope);
        /** @var array<string, string> $ids */
        $ids = $this->connection->fetchAllKeyValue(
            <<<SQL
                SELECT song.public_id, song.id
                FROM songs song
                JOIN albums album ON album.id = song.album_id
                WHERE song.public_id IN (:ids) AND $libraries
                SQL,
            ['ids' => $publicIds, ...self::libraries($scope)],
            ['ids' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING],
        );

        return array_map(static fn (string $publicId): ?Uuid => isset($ids[$publicId]) ? Uuid::fromString($ids[$publicId]) : null, $publicIds);
    }

    public function songIdsOfAlbum(Uuid $album, LibraryReadScope $scope): array
    {
        $libraries = self::readable($scope);
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            <<<SQL
                SELECT song.id
                FROM songs song
                JOIN albums album ON album.id = song.album_id
                WHERE song.album_id = :album AND $libraries
                ORDER BY COALESCE(song.disc, 1), song.track NULLS LAST, song.title, song.id
                SQL,
            ['album' => $album->toString(), ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    public function songIdsNamed(string $title, string $artist, LibraryReadScope $scope): array
    {
        $libraries = self::readable($scope);
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            <<<SQL
                SELECT song.id
                FROM songs song
                JOIN albums album ON album.id = song.album_id
                WHERE LOWER(song.title) = LOWER(:title) AND $libraries
                  AND (CAST(:artist AS text) = '' OR EXISTS (
                      SELECT 1
                      FROM artist_song credit
                      WHERE credit.song_id = song.id AND credit.role = :primary AND LOWER(credit.credited_name) = LOWER(:artist)
                  ))
                ORDER BY song.id
                SQL,
            ['title' => $title, 'artist' => $artist, 'primary' => ArtistRole::Primary->value, ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    public function genres(LibraryReadScope $scope): array
    {
        $libraries = self::readable($scope);
        /** @var list<array{name: string, songs: int, albums: int}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT genre.name, COUNT(DISTINCT song.id) AS songs, COUNT(DISTINCT album.id) AS albums
                FROM genres genre
                JOIN genre_song link ON link.genre_id = genre.id
                JOIN songs song ON song.id = link.song_id
                JOIN albums album ON album.id = song.album_id
                WHERE $libraries
                GROUP BY genre.id, genre.name
                ORDER BY LOWER(genre.name)
                SQL,
            self::libraries($scope),
            ['libraries' => ArrayParameterType::STRING],
        );

        return array_map(
            static fn (array $row): array => ['name' => $row['name'], 'songCount' => $row['songs'], 'albumCount' => $row['albums']],
            $rows,
        );
    }

    public function collection(LibraryReadScope $scope): SubsonicCollection
    {
        $libraries = $scope->isUnrestricted() ? 'TRUE' : 'library.id IN (:libraries)';
        /** @var array{songs: int|string, scanning: bool, changed_at: ?string} $row */
        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT COALESCE(SUM(content.songs), 0) AS songs,
                       COALESCE(BOOL_OR(library.scan_status = 'scanning'), FALSE) AS scanning,
                       MAX(GREATEST(content.changed_at, library.last_scan)) AS changed_at
                FROM libraries library
                CROSS JOIN LATERAL (
                    SELECT COUNT(song.id) AS songs, MAX(album.updated_at) AS changed_at
                    FROM albums album
                    LEFT JOIN songs song ON song.album_id = album.id
                    WHERE album.library_id = library.id
                ) content
                WHERE library.type = 'music' AND $libraries
                SQL,
            self::libraries($scope),
            ['libraries' => ArrayParameterType::STRING],
        );

        return new SubsonicCollection(
            (int) $row['songs'],
            $row['scanning'],
            $row['changed_at'] === null ? null : new DateTimeImmutable($row['changed_at']),
        );
    }

    /** @return list<Uuid> */
    private function songIdsBy(string $order, SubsonicFilter $filter, LibraryReadScope $scope, int $offset, int $limit): array
    {
        $conditions = [
            self::readable($scope),
            ...self::years($filter, 'COALESCE(song.year, album.year)'),
            ...($filter->artist === null ? [] : ['EXISTS (SELECT 1 FROM artist_song credit WHERE credit.song_id = song.id AND credit.artist_id = :artist)']),
            ...($filter->genre === null ? [] : [<<<'SQL'
                EXISTS (
                    SELECT 1
                    FROM genre_song link
                    JOIN genres genre ON genre.id = link.genre_id
                    WHERE link.song_id = song.id AND (LOWER(genre.name) = LOWER(:genre) OR genre.slug = LOWER(:genre))
                )
                SQL]),
        ];

        return $this->ids(
            'SELECT song.id FROM songs song JOIN albums album ON album.id = song.album_id',
            $conditions,
            $order,
            $filter,
            $scope,
            $offset,
            $limit,
        );
    }

    /**
     * @param list<string> $conditions
     *
     * @return list<Uuid>
     */
    private function ids(
        string $select,
        array $conditions,
        string $order,
        SubsonicFilter $filter,
        LibraryReadScope $scope,
        int $offset,
        int $limit,
    ): array {
        $where = implode(' AND ', $conditions);
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            "$select WHERE $where ORDER BY $order LIMIT :limit OFFSET :offset",
            [
                'limit' => $limit,
                'offset' => $offset,
                'primary' => ArtistRole::Primary->value,
                'fromYear' => $filter->fromYear,
                'toYear' => $filter->toYear,
                'genre' => $filter->genre,
                'artist' => $filter->artist?->toString(),
                ...self::libraries($scope),
            ],
            [
                'limit' => ParameterType::INTEGER,
                'offset' => ParameterType::INTEGER,
                'fromYear' => ParameterType::INTEGER,
                'toYear' => ParameterType::INTEGER,
                'libraries' => ArrayParameterType::STRING,
            ],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    /** @return list<string> */
    private static function years(SubsonicFilter $filter, string $year): array
    {
        return [
            ...($filter->fromYear === null ? [] : ["$year >= :fromYear"]),
            ...($filter->toYear === null ? [] : ["$year <= :toYear"]),
        ];
    }

    private static function readable(LibraryReadScope $scope): string
    {
        return $scope->isUnrestricted() ? 'TRUE' : 'album.library_id IN (:libraries)';
    }

    /** @return array<string, list<string>> the scope's libraries as the `libraries` parameter; none for an unrestricted scope */
    private static function libraries(LibraryReadScope $scope): array
    {
        return $scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()];
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<string>
     */
    private static function strings(array $ids): array
    {
        return array_map(static fn (Uuid $id): string => $id->toString(), $ids);
    }

    /**
     * @template T of SubsonicSong|SubsonicAlbum|SubsonicArtist
     *
     * @param list<Uuid> $ids
     * @param list<T>    $items
     *
     * @return list<T>
     */
    private static function inOrder(array $ids, array $items): array
    {
        $places = self::strings($ids) |> array_flip(...);
        usort($items, static fn (object $a, object $b): int => $places[$a->id->toString()] <=> $places[$b->id->toString()]);

        return $items;
    }

    /** @param SongRow $row */
    private static function song(array $row): SubsonicSong
    {
        return new SubsonicSong(
            id: Uuid::fromString($row['id']),
            publicId: $row['public_id'],
            title: $row['title'],
            albumId: Uuid::fromString($row['album_id']),
            albumPublicId: $row['album_public_id'],
            albumTitle: $row['album_title'],
            albumHasCover: $row['album_has_cover'],
            artists: self::credits($row['artists']),
            albumArtists: self::credits($row['album_artists']),
            genres: self::names($row['genres']),
            track: $row['track'],
            disc: $row['disc'],
            year: $row['year'],
            size: $row['size'],
            mimeType: $row['mime_type'],
            path: $row['path'],
            length: (float) $row['length'],
            bitrate: $row['bitrate'],
            sampleRate: $row['sample_rate'],
            channels: $row['channels'],
            createdAt: new DateTimeImmutable($row['created_at']),
        );
    }

    /** @param AlbumRow $row */
    private static function album(array $row): SubsonicAlbum
    {
        return new SubsonicAlbum(
            id: Uuid::fromString($row['id']),
            publicId: $row['public_id'],
            title: $row['title'],
            artists: self::credits($row['artists']),
            genres: self::names($row['genres']),
            year: $row['year'],
            hasCover: $row['has_cover'],
            songCount: $row['song_count'],
            length: (float) $row['length'],
            createdAt: new DateTimeImmutable($row['created_at']),
        );
    }

    /** @param ArtistRow $row */
    private static function artist(array $row): SubsonicArtist
    {
        return new SubsonicArtist(
            id: Uuid::fromString($row['id']),
            publicId: $row['public_id'],
            name: $row['name'],
            hasCover: $row['has_cover'],
            albumCount: $row['album_count'],
            updatedAt: new DateTimeImmutable($row['updated_at']),
        );
    }

    /** @return list<Credit> */
    private static function credits(?string $json): array
    {
        /** @var list<Credit> */
        return json_decode($json ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function names(?string $json): array
    {
        /** @var list<string> */
        return json_decode($json ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }
}

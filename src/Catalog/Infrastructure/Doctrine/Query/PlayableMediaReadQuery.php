<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine\Query;

use App\Catalog\Application\Dto\PlayableMedia;
use App\Catalog\Application\Port\PlayableMediaReadInterface;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\ValueObject\ArtistRole;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Applies the catalogue's own visibility: a video through the video repository's library check,
 * an episode through its series' library and the availability of its files, and a song or album
 * through the album's library. Titles come only from movies and episodes the scope can see.
 *
 * @phpstan-type SongRow array{id: string, public_id: string, title: string, artist: ?string, album_public_id: string}
 */
final readonly class PlayableMediaReadQuery implements PlayableMediaReadInterface
{
    public function __construct(
        private Connection $connection,
        private VideoPortInterface $videos,
        private VideoWorkAvailability $availability,
    ) {
    }

    public function video(PublicId $videoId, LibraryReadScope $scope): ?PlayableMedia
    {
        if (!$this->videos->isVisibleByPublicId($videoId, $scope)) {
            return null;
        }

        /** @var array{id: string, path: string}|false $video */
        $video = $this->connection->fetchAssociative('SELECT id, path FROM videos WHERE public_id = :video', ['video' => $videoId->toString()]);
        if ($video === false) {
            return null;
        }

        $title = $this->videoTitle($video['id'], $scope);

        return new PlayableMedia(
            Uuid::fromString($video['id']),
            $videoId,
            $title['title'] ?? basename($video['path']),
            $title['subtitle'] ?? null,
            $title['artwork'] ?? null,
            $title === null || $title['episode_public_id'] === null ? null : PublicId::fromString($title['episode_public_id']),
        );
    }

    public function episode(PublicId $episodeId, ?PublicId $videoId, LibraryReadScope $scope): ?PlayableMedia
    {
        /** @var array{id: string, name: string, still_url: ?string, series_name: string, poster_url: ?string, library_id: string}|false $episode */
        $episode = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT e.id, e.name, e.still_url, s.name AS series_name, s.poster_url, s.library_id
                FROM tv_episodes e
                JOIN tv_series s ON s.id = e.series_id
                WHERE e.retired = FALSE AND e.id = COALESCE(
                    (SELECT id FROM tv_episodes WHERE public_id = :episode),
                    (SELECT episode_id FROM merged_tv_episodes WHERE public_id = :episode)
                )
                SQL,
            ['episode' => $episodeId->toString()],
        );
        if ($episode === false || !$scope->allows(Uuid::fromString($episode['library_id']))) {
            return null;
        }

        $files = $this->availability->files('episode', [$episode['id'] => $episode['library_id']])[$episode['id']] ?? [];
        $file = $videoId === null
            ? ($files[0] ?? null)
            : array_find($files, static fn (array $file): bool => $file['public_id'] === $videoId->toString());
        if ($file === null) {
            return null;
        }

        return new PlayableMedia(
            Uuid::fromString($file['video_id']),
            PublicId::fromString($file['public_id']),
            $episode['name'],
            $episode['series_name'],
            $episode['still_url'] ?? $episode['poster_url'],
            $episodeId,
        );
    }

    public function song(PublicId $songId, LibraryReadScope $scope): ?PlayableMedia
    {
        $rows = $this->songs('s.public_id = :song', ['song' => $songId->toString()], $scope);

        return $rows === [] ? null : self::songMedia($rows[0]);
    }

    public function albumSongs(PublicId $albumId, LibraryReadScope $scope): ?array
    {
        $album = $this->connection->fetchAssociative(
            'SELECT library_id FROM albums WHERE public_id = :album',
            ['album' => $albumId->toString()],
        );
        if ($album === false || !$scope->allows(Uuid::fromString((string) $album['library_id']))) {
            return null;
        }

        return array_map(self::songMedia(...), $this->songs('a.public_id = :album', ['album' => $albumId->toString()], $scope));
    }

    /**
     * The movie or episode the scope sees the video as: a movie first, then the episode its
     * placement lists first.
     *
     * @return array{title: string, subtitle: ?string, artwork: ?string, episode_public_id: ?string}|null
     */
    private function videoTitle(string $videoId, LibraryReadScope $scope): ?array
    {
        $libraries = $scope->isUnrestricted() ? '' : ' AND library_id IN (:libraries)';
        /** @var array{title: string, subtitle: ?string, artwork: ?string, episode_public_id: ?string}|false $title */
        $title = $this->connection->fetchAssociative(
            <<<SQL
                SELECT title, subtitle, artwork, episode_public_id
                FROM (
                    SELECT m.title, NULL AS subtitle, m.poster_url AS artwork, NULL AS episode_public_id, m.library_id, 0 AS rank, 0 AS sort_order
                    FROM movie_video mv
                    JOIN movies m ON m.id = mv.movie_id
                    WHERE mv.video_id = :video
                    UNION ALL
                    SELECT m.title, NULL, m.poster_url, NULL, p.library_id, 0, p.sort_order
                    FROM video_placements p
                    JOIN movies m ON m.id = p.movie_id
                    WHERE p.video_id = :video AND p.extra_kind IS NULL
                    UNION ALL
                    SELECT e.name, s.name, coalesce(e.still_url, s.poster_url), e.public_id, p.library_id, 1, link.sort_order
                    FROM video_placements p
                    JOIN video_placement_episode link ON link.placement_id = p.id
                    JOIN tv_episodes e ON e.id = link.episode_id
                    JOIN tv_series s ON s.id = e.series_id
                    WHERE p.video_id = :video AND p.extra_kind IS NULL AND e.retired = FALSE
                ) titles
                WHERE TRUE{$libraries}
                ORDER BY rank, sort_order
                LIMIT 1
                SQL,
            ['video' => $videoId, ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );

        return $title === false ? null : $title;
    }

    /**
     * The songs the condition selects that the scope can see, by disc and track number.
     *
     * @param array<string, string> $parameters
     *
     * @return list<SongRow>
     */
    private function songs(string $condition, array $parameters, LibraryReadScope $scope): array
    {
        $libraries = $scope->isUnrestricted() ? '' : ' AND a.library_id IN (:libraries)';

        /** @var list<SongRow> */
        return $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT s.id, s.public_id, s.title, credit.credited_name AS artist, a.public_id AS album_public_id
                FROM songs s
                JOIN albums a ON a.id = s.album_id
                LEFT JOIN LATERAL (
                    SELECT ars.credited_name
                    FROM artist_song ars
                    WHERE ars.song_id = s.id AND ars.role = :primary
                    ORDER BY ars.credited_name, ars.artist_id
                    LIMIT 1
                ) credit ON TRUE
                WHERE {$condition}{$libraries}
                ORDER BY s.disc NULLS LAST, s.track NULLS LAST, s.title, s.id
                SQL,
            [...$parameters, 'primary' => ArtistRole::Primary->value, ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );
    }

    public function albumCoverImageId(PublicId $albumId): ?Uuid
    {
        $cover = $this->connection->fetchOne(
            'SELECT cover_image_id FROM albums WHERE public_id = :album',
            ['album' => $albumId->toString()],
        );

        return is_string($cover) ? Uuid::fromString($cover) : null;
    }

        /** @return array<string, list<string>> the scope's libraries as the `libraries` parameter; none for an unrestricted scope */
    private static function libraries(LibraryReadScope $scope): array
    {
        return $scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()];
    }

    /** @param SongRow $row */
    private static function songMedia(array $row): PlayableMedia
    {
        return new PlayableMedia(
            Uuid::fromString($row['id']),
            PublicId::fromString($row['public_id']),
            $row['title'],
            $row['artist'],
            $row['album_public_id'],
        );
    }
}

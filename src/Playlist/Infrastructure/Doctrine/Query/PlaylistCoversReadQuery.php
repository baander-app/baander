<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure\Doctrine\Query;

use App\Playlist\Domain\ReadModel\PlaylistCover;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The covers that stand for playlists: those of the first different albums among the songs that a scope shows.
 *
 * SQL because DQL has no lateral join, and Playlist maps neither songs nor albums.
 */
final readonly class PlaylistCoversReadQuery
{
    private const int MOST = 4;

    /** Most playlists have their covers among this many songs, and no index gives the songs in their order. */
    private const int FIRST_SONGS = 100;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<Uuid> $playlists
     *
     * @return array<string, list<PlaylistCover>> by playlist UUID, in the order of the songs; a playlist without a cover is absent
     */
    public function of(array $playlists, LibraryReadScope $scope): array
    {
        if (!$scope->isUnrestricted() && $scope->getLibraryIds() === []) {
            return [];
        }

        $ids = array_map(static fn (Uuid $playlist): string => $playlist->toString(), $playlists);
        $covers = $this->among(self::FIRST_SONGS, $ids, $scope);
        $short = array_values(array_filter($ids, static fn (string $id): bool => count($covers[$id] ?? []) < self::MOST));

        return array_replace($covers, $this->among(null, $short, $scope));
    }

    /**
     * @param int|null $songs how many of a playlist's songs to look at, or all
     * @param list<string> $playlists
     *
     * @return array<string, list<PlaylistCover>>
     */
    private function among(?int $songs, array $playlists, LibraryReadScope $scope): array
    {
        if ($playlists === []) {
            return [];
        }

        $libraries = $scope->isUnrestricted() ? 'TRUE' : 'album.library_id IN (:libraries)';
        /** @var list<array{playlist_id: string, public_id: string, blurhash: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT playlist.id AS playlist_id, image.public_id, image.blurhash
                FROM playlists playlist
                CROSS JOIN LATERAL (
                    SELECT album.cover_image_id, MIN(entry.position) AS first_position
                    FROM (
                        SELECT song_id, position FROM playlist_song
                        WHERE playlist_id = playlist.id
                        ORDER BY position, song_id
                        LIMIT CAST(:songs AS bigint)
                    ) entry
                    JOIN songs song ON song.id = entry.song_id
                    JOIN albums album ON album.id = song.album_id
                    WHERE album.cover_image_id IS NOT NULL AND $libraries
                    GROUP BY album.cover_image_id
                    ORDER BY first_position, album.cover_image_id
                    LIMIT :most
                ) cover
                JOIN images image ON image.id = cover.cover_image_id
                WHERE playlist.id IN (:playlists)
                ORDER BY playlist.id, cover.first_position, cover.cover_image_id
                SQL,
            [
                'songs' => $songs,
                'most' => self::MOST,
                'playlists' => $playlists,
                ...($scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()]),
            ],
            [
                'songs' => ParameterType::INTEGER,
                'most' => ParameterType::INTEGER,
                'playlists' => ArrayParameterType::STRING,
                'libraries' => ArrayParameterType::STRING,
            ],
        );

        $covers = [];
        foreach ($rows as $row) {
            $covers[$row['playlist_id']][] = new PlaylistCover($row['public_id'], $row['blurhash']);
        }

        return $covers;
    }
}

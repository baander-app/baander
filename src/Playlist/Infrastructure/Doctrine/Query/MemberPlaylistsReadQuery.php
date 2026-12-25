<?php

declare(strict_types=1);

namespace App\Playlist\Infrastructure\Doctrine\Query;

use App\Playlist\Application\DTO\MemberPlaylist;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * SQL because DQL has no lateral join, and Playlist maps neither songs nor albums.
 *
 * @phpstan-type PlaylistRow array{
 *     id: string, public_id: string, name: string, description: ?string, is_public: bool, is_own: bool, owner_name: string,
 *     may_change_songs: bool, song_count: int|string, length: float|string, created_at: string, updated_at: string
 * }
 */
final readonly class MemberPlaylistsReadQuery
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return list<MemberPlaylist> by name */
    public function all(Uuid $member, LibraryReadScope $scope): array
    {
        return $this->select('', [], $member, $scope);
    }

    public function find(PublicId $playlist, Uuid $member, LibraryReadScope $scope): ?MemberPlaylist
    {
        return $this->select('AND playlist.public_id = :playlist', ['playlist' => $playlist->toString()], $member, $scope)[0] ?? null;
    }

    /** @return list<Uuid> */
    public function songsOf(Uuid $playlist, LibraryReadScope $scope): array
    {
        $libraries = self::readable($scope);
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            <<<SQL
                SELECT entry.song_id
                FROM playlist_song entry
                JOIN songs song ON song.id = entry.song_id
                JOIN albums album ON album.id = song.album_id
                WHERE entry.playlist_id = :playlist AND $libraries
                ORDER BY entry.position, entry.song_id
                SQL,
            ['playlist' => $playlist->toString(), ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<MemberPlaylist>
     */
    private function select(string $condition, array $parameters, Uuid $member, LibraryReadScope $scope): array
    {
        $libraries = self::readable($scope);
        /** @var list<PlaylistRow> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT playlist.id, playlist.public_id, playlist.name, playlist.description, playlist.is_public,
                       playlist.user_id = :member AS is_own, owner.name AS owner_name,
                       (playlist.user_id = :member OR playlist.is_collaborative) AND NOT playlist.is_smart AS may_change_songs,
                       contents.song_count, contents.length, playlist.created_at, playlist.updated_at
                FROM playlists playlist
                JOIN users owner ON owner.id = playlist.user_id
                CROSS JOIN LATERAL (
                    SELECT COUNT(*) AS song_count, COALESCE(SUM(song.length), 0) AS length
                    FROM playlist_song entry
                    JOIN songs song ON song.id = entry.song_id
                    JOIN albums album ON album.id = song.album_id
                    WHERE entry.playlist_id = playlist.id AND $libraries
                ) contents
                WHERE (
                    playlist.user_id = :member
                    OR EXISTS (SELECT 1 FROM playlist_collaborators shared WHERE shared.playlist_id = playlist.id AND shared.user_id = :member)
                ) $condition
                ORDER BY playlist.name, playlist.id
                SQL,
            [...$parameters, 'member' => $member->toString(), ...self::libraries($scope)],
            ['libraries' => ArrayParameterType::STRING],
        );

        return array_map(self::playlist(...), $rows);
    }

    /** @param PlaylistRow $row */
    private static function playlist(array $row): MemberPlaylist
    {
        return new MemberPlaylist(
            id: Uuid::fromString($row['id']),
            publicId: PublicId::fromString($row['public_id']),
            name: $row['name'],
            description: $row['description'],
            isPublic: $row['is_public'],
            isOwn: $row['is_own'],
            ownerName: $row['owner_name'],
            mayChangeSongs: $row['may_change_songs'],
            songCount: (int) $row['song_count'],
            length: (float) $row['length'],
            createdAt: new DateTimeImmutable($row['created_at']),
            updatedAt: new DateTimeImmutable($row['updated_at']),
        );
    }

    private static function readable(LibraryReadScope $scope): string
    {
        return $scope->isUnrestricted() ? 'TRUE' : 'album.library_id IN (:libraries)';
    }

    /** @return array{libraries?: list<string>} */
    private static function libraries(LibraryReadScope $scope): array
    {
        return $scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()];
    }
}

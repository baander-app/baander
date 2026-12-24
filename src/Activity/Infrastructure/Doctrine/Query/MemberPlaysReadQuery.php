<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Query;

use App\Activity\Application\DTO\MemberPlays;
use App\Activity\Application\Port\MemberPlaysOrder;
use App\Activity\Application\Port\MemberPlaysReadInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class MemberPlaysReadQuery implements MemberPlaysReadInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function ofSongs(Uuid $member, array $songs): array
    {
        return $this->plays('activity.song_id', $member, $songs);
    }

    public function ofAlbums(Uuid $member, array $albums): array
    {
        return $this->plays('song.album_id', $member, $albums);
    }

    public function playedAlbums(Uuid $member, MemberPlaysOrder $order, LibraryReadScope $scope, int $offset, int $limit): array
    {
        $libraries = self::readable($scope);
        $ranking = match ($order) {
            MemberPlaysOrder::MostPlayed => 'SUM(activity.play_count) DESC, MAX(activity.last_played_at) DESC',
            MemberPlaysOrder::LastPlayed => 'MAX(activity.last_played_at) DESC',
        };

        return $this->ids(
            <<<SQL
                SELECT song.album_id
                FROM media_activities activity
                JOIN songs song ON song.id = activity.song_id
                JOIN albums album ON album.id = song.album_id
                WHERE activity.user_id = :member
                  AND activity.play_count > 0
                  AND activity.last_played_at IS NOT NULL
                  AND $libraries
                GROUP BY song.album_id
                ORDER BY $ranking, song.album_id
                LIMIT :limit OFFSET :offset
                SQL,
            ['offset' => $offset],
            $member,
            $scope,
            $limit,
        );
    }

    public function playedSongsOf(Uuid $artist, Uuid $member, LibraryReadScope $scope, int $limit): array
    {
        $libraries = self::readable($scope);

        return $this->ids(
            <<<SQL
                SELECT song.id
                FROM media_activities activity
                JOIN songs song ON song.id = activity.song_id
                JOIN albums album ON album.id = song.album_id
                WHERE activity.user_id = :member
                  AND activity.play_count > 0
                  AND EXISTS (SELECT 1 FROM artist_song credit WHERE credit.song_id = song.id AND credit.artist_id = :artist)
                  AND $libraries
                GROUP BY song.id
                ORDER BY SUM(activity.play_count) DESC, MAX(activity.last_played_at) DESC NULLS LAST, song.id
                LIMIT :limit
                SQL,
            ['artist' => $artist->toString()],
            $member,
            $scope,
            $limit,
        );
    }

    /**
     * @param array<string, int|string> $parameters
     *
     * @return list<Uuid>
     */
    private function ids(string $sql, array $parameters, Uuid $member, LibraryReadScope $scope, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            $sql,
            [
                ...$parameters,
                'member' => $member->toString(),
                'limit' => $limit,
                ...($scope->isUnrestricted() ? [] : ['libraries' => $scope->getLibraryIds()]),
            ],
            [
                'limit' => ParameterType::INTEGER,
                'offset' => ParameterType::INTEGER,
                'libraries' => ArrayParameterType::STRING,
            ],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    private static function readable(LibraryReadScope $scope): string
    {
        return $scope->isUnrestricted() ? 'TRUE' : 'album.library_id IN (:libraries)';
    }

    /**
     * @param list<Uuid> $items
     *
     * @return array<string, MemberPlays>
     */
    private function plays(string $column, Uuid $member, array $items): array
    {
        if ($items === []) {
            return [];
        }
        /** @var list<array{item: string, plays: int|string, last_played_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT $column AS item, SUM(activity.play_count) AS plays, MAX(activity.last_played_at) AS last_played_at
                FROM media_activities activity
                JOIN songs song ON song.id = activity.song_id
                WHERE activity.user_id = :member
                  AND $column IN (:items)
                  AND activity.play_count > 0
                  AND activity.last_played_at IS NOT NULL
                GROUP BY $column
                SQL,
            [
                'member' => $member->toString(),
                'items' => array_map(static fn (Uuid $item): string => $item->toString(), $items),
            ],
            ['items' => ArrayParameterType::STRING],
        );
        $plays = [];
        foreach ($rows as $row) {
            $plays[$row['item']] = new MemberPlays((int) $row['plays'], new DateTimeImmutable($row['last_played_at']));
        }

        return $plays;
    }
}

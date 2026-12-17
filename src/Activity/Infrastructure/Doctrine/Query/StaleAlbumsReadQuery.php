<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Query;

use App\Activity\Application\DTO\StaleAlbumPlays;
use App\Activity\Application\Port\StaleAlbumsReadInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class StaleAlbumsReadQuery implements StaleAlbumsReadInterface
{
    public const string SQL = <<<'SQL'
        SELECT activity.album_id AS album_id,
               MAX(activity.last_played_at) AS last_played_at,
               SUM(activity.play_count) AS play_count
        FROM media_activities activity
        WHERE activity.user_id = :member
          AND activity.song_id IS NOT NULL
          AND activity.album_id IS NOT NULL
          AND activity.last_played_at IS NOT NULL
        GROUP BY activity.album_id
        HAVING MAX(activity.last_played_at) < :cutoff
        ORDER BY SUM(activity.play_count) DESC, MAX(activity.last_played_at), activity.album_id
        LIMIT :limit
        SQL;

    public function __construct(private Connection $connection) {}

    public function lastPlayedBefore(Uuid $member, DateTimeImmutable $cutoff, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            self::SQL,
            ['member' => $member->toString(), 'cutoff' => $cutoff->format('Y-m-d H:i:s.uP'), 'limit' => $limit],
            ['member' => ParameterType::STRING, 'cutoff' => ParameterType::STRING, 'limit' => ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): StaleAlbumPlays => new StaleAlbumPlays(
                Uuid::fromString((string) $row['album_id']),
                new DateTimeImmutable((string) $row['last_played_at']),
                (int) $row['play_count'],
            ),
            $rows,
        );
    }
}

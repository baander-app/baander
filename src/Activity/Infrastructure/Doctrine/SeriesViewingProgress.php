<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\SeriesViewingProgressPortInterface;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LogicException;

final readonly class SeriesViewingProgress implements SeriesViewingProgressPortInterface
{
    public function __construct(private Connection $connection) {}

    public function recordPlayback(Uuid $memberId, Uuid $seriesId, DateTimeImmutable $reportedAt, ?Uuid $completedEpisodeId = null): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Series progress requires the playback transaction.');
        }
        // DQL has no conditional upsert; compare with the stored playback time atomically across files.
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO series_viewing_progress (id, user_id, series_id, last_played_at, completed_episode_id, completed_at)
            VALUES (:id, :member, :series, :reported, :episode, :completed)
            ON CONFLICT (user_id, series_id) DO UPDATE
            SET last_played_at = GREATEST(series_viewing_progress.last_played_at, EXCLUDED.last_played_at),
                completed_episode_id = CASE WHEN EXCLUDED.completed_at IS NOT NULL
                    AND EXCLUDED.completed_at > series_viewing_progress.last_played_at
                    THEN EXCLUDED.completed_episode_id ELSE series_viewing_progress.completed_episode_id END,
                completed_at = CASE WHEN EXCLUDED.completed_at IS NOT NULL
                    AND EXCLUDED.completed_at > series_viewing_progress.last_played_at
                    THEN EXCLUDED.completed_at ELSE series_viewing_progress.completed_at END
            SQL, [
            'id' => Uuid::v7(), 'member' => $memberId, 'series' => $seriesId,
            'reported' => $reportedAt, 'episode' => $completedEpisodeId,
            'completed' => $completedEpisodeId === null ? null : $reportedAt,
        ], [
            'id' => 'uuid', 'member' => 'uuid', 'series' => 'uuid',
            'reported' => 'datetime_immutable', 'episode' => 'uuid', 'completed' => 'datetime_immutable',
        ]);
    }
}

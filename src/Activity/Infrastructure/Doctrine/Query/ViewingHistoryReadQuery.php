<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Query;

use App\Activity\Application\Port\ViewingHistoryReadInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

final readonly class ViewingHistoryReadQuery implements ViewingHistoryReadInterface
{
    public function __construct(private Connection $connection) {}

    public function resumes(Uuid $memberId, int $offset, int $limit, ?string $kind = null): array
    {
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        $limit = min(self::MAX_RESUME_BATCH_SIZE, $limit);
        $query = $this->connection->createQueryBuilder()
            ->select('video_id', 'origin_placement_id', 'origin_episode_id', 'origin_movie_id', 'position_seconds', 'last_played_at')
            ->from('resume_positions')
            ->where('user_id = :member')->setParameter('member', $memberId->toString())
            ->andWhere('position_seconds > 0 AND origin_placement_id IS NOT NULL AND last_played_at IS NOT NULL')
            ->orderBy('last_played_at', 'DESC')->addOrderBy('video_id', 'DESC')
            ->setFirstResult($offset)->setMaxResults($limit);
        if ($kind !== null) {
            $query->andWhere(match ($kind) {
                'episode' => 'origin_episode_id IS NOT NULL',
                'movie' => 'origin_movie_id IS NOT NULL',
                default => 'FALSE',
            });
        }
        $rows = $query->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'videoId' => $row['video_id'],
            'placementId' => $row['origin_placement_id'],
            'episodeId' => $row['origin_episode_id'],
            'movieId' => $row['origin_movie_id'],
            'positionSeconds' => (float) $row['position_seconds'],
            'lastPlayedAt' => $row['last_played_at'],
        ], $rows);
    }

    public function series(Uuid $memberId, int $offset, int $limit, ?\DateTimeImmutable $activeSince = null): array
    {
        $offset = max(0, $offset);
        $limit = max(1, $limit);
        $limit = min(100, $limit);
        $query = $this->connection->createQueryBuilder()
            ->select('series_id', 'last_played_at', 'completed_episode_id', 'completed_at')
            ->from('series_viewing_progress')
            ->where('user_id = :member')->setParameter('member', $memberId->toString())
            ->andWhere('completed_episode_id IS NOT NULL')
            ->orderBy('last_played_at', 'DESC')->addOrderBy('series_id')
            ->setFirstResult($offset)->setMaxResults($limit);
        if ($activeSince !== null) {
            $query->andWhere('last_played_at > :cutoff')->setParameter('cutoff', $activeSince, Types::DATETIME_IMMUTABLE);
        }
        $rows = $query->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row): array => [
            'seriesId' => $row['series_id'],
            'lastPlayedAt' => $row['last_played_at'],
            'completedEpisodeId' => $row['completed_episode_id'],
            'completedAt' => $row['completed_at'],
        ], $rows);
    }
}

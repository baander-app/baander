<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\DTO\EpisodeAdvanceProgress as Advance;
use App\Activity\Application\Port\EpisodeAdvanceProgressPortInterface;
use App\Activity\Application\Port\SeriesViewingProgressPortInterface;
use App\Activity\Domain\Model\WatchedMark;
use App\Activity\Domain\Repository\ResumePositionRepositoryInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Catalog\Application\Dto\WatchableTarget;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

final readonly class EpisodeAdvanceProgress implements EpisodeAdvanceProgressPortInterface
{
    public function __construct(
        private Connection $connection,
        private WatchableTitlePortInterface $titles,
        private ResumePositionRepositoryInterface $positions,
        private WatchedMarkRepositoryInterface $marks,
        private SeriesViewingProgressPortInterface $series,
    ) {}

    public function acknowledge(Advance $progress): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('An applied episode advance requires the acknowledgement transaction.');
        }
        if (!is_finite($progress->targetPositionSeconds) || $progress->targetPositionSeconds < 0) {
            throw new InvalidInputException('The successor position must be finite and nonnegative.');
        }
        $source = $this->titles->forProgress($progress->memberId, $progress->sourceVideoPublicId, 'episode', $progress->sourceEpisodePublicId)
            ?? throw new NotFoundException('The departing episode is unavailable.');
        $target = $this->titles->forProgress($progress->memberId, $progress->targetVideoPublicId, 'episode', $progress->targetEpisodePublicId)
            ?? throw new NotFoundException('The successor episode is unavailable.');
        if ($source->episodeId === null || $source->seriesId === null || $target->episodeId === null || $target->placementId === null
            || $target->seriesId === null || !$source->seriesId->equals($target->seriesId) || $source->episodeId->equals($target->episodeId)) {
            throw new InvalidInputException('An episode advance requires distinct episodes in the same series.');
        }
        $fullFile = $progress->sourceCompletionPositionSeconds !== null;
        if ($fullFile && (!is_finite($progress->sourceCompletionPositionSeconds)
            || $source->durationSeconds === null || $source->durationSeconds <= 0
            || $progress->sourceCompletionPositionSeconds <= $source->durationSeconds * 0.9)) {
            throw new InvalidInputException('A full-file advance requires an observed completed source file.');
        }
        if ($target->durationSeconds !== null && $progress->targetPositionSeconds > $target->durationSeconds) {
            throw new InvalidInputException('The successor position exceeds its file duration.');
        }
        if (!$source->videoId->equals($target->videoId)) {
            $this->positions->clear($progress->memberId, [$source->videoId], $progress->acknowledgedAt);
        }
        // DQL has no conditional upsert; replace the origin and its stale-report fence only if this acknowledgement is current.
        $accepted = $this->connection->fetchOne(<<<'SQL'
            INSERT INTO resume_positions (id, user_id, video_id, position_seconds, reported_at, last_played_at,
                protected_through_at, origin_placement_id, origin_episode_id, origin_movie_id)
            VALUES (:id, :member, :video, :position, :observed, :observed, :observed, :placement, :episode, NULL)
            ON CONFLICT (user_id, video_id) DO UPDATE
            SET position_seconds = EXCLUDED.position_seconds,
                reported_at = EXCLUDED.reported_at, last_played_at = EXCLUDED.last_played_at,
                protected_through_at = EXCLUDED.protected_through_at,
                origin_placement_id = EXCLUDED.origin_placement_id,
                origin_episode_id = EXCLUDED.origin_episode_id, origin_movie_id = NULL
            WHERE resume_positions.reported_at <= EXCLUDED.reported_at
            RETURNING id
            SQL, [
            'id' => Uuid::v7(), 'member' => $progress->memberId, 'video' => $target->videoId,
            'position' => $progress->targetPositionSeconds, 'observed' => $progress->acknowledgedAt,
            'placement' => $target->placementId, 'episode' => $target->episodeId,
        ], [
            'id' => 'uuid', 'member' => 'uuid', 'video' => 'uuid', 'position' => 'float',
            'observed' => 'datetime_immutable', 'placement' => 'uuid', 'episode' => 'uuid',
        ]);
        if ($accepted === false) {
            throw new InvalidInputException('A newer viewing has already updated the successor.');
        }
        $marks = $fullFile
            ? array_map(
                static fn (WatchableTarget $target): WatchedMark => $target->kind === 'episode'
                    ? WatchedMark::episode($progress->memberId, $target->id, $progress->acknowledgedAt)
                    : WatchedMark::movie($progress->memberId, $target->id, $progress->acknowledgedAt),
                $source->targets,
            )
            : [WatchedMark::episode($progress->memberId, $source->episodeId, $progress->acknowledgedAt)];
        $this->marks->saveMany($marks);
        $completedEpisode = $fullFile ? $source->lastCompletedEpisodeId : $source->episodeId;
        $this->series->recordPlayback($progress->memberId, $source->seriesId, $progress->acknowledgedAt, $completedEpisode);
    }
}

<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\DTO\WatchedMarkMapping;
use App\Activity\Application\Port\WatchedMarkMovePortInterface;
use App\Activity\Domain\Repository\WatchedMarkRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ArrayParameterType;
use LogicException;
use App\Activity\Application\DTO\WatchedMarkEpisodeMerge;
use App\Activity\Application\DTO\WatchedMarkVideoMove;

final readonly class WatchedMarkMove implements WatchedMarkMovePortInterface
{
    public function __construct(private Connection $connection, private WatchedMarkRepositoryInterface $marks) {}

    public function move(Uuid $operationId, array $videos, array $retainedEpisodeIds, array $mergedEpisodes = []): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Watched marks must move inside the placement transaction.');
        }
        // DQL has no conflict fence; the durable receipt and all mark writes share the placement commit.
        if ($this->connection->executeStatement(
            'INSERT INTO watched_mark_moves (operation_id) VALUES (?) ON CONFLICT (operation_id) DO NOTHING',
            [$operationId],
            ['uuid'],
        ) === 0) {
            return;
        }
        $sources = [];
        foreach ($videos as $video) {
            foreach ($video->beforeEpisodeIds as $episodeId) {
                $sources[$episodeId->toString()] = $episodeId;
            }
        }
        foreach ($mergedEpisodes as $merge) {
            $sources[$merge->sourceEpisodeId->toString()] = $merge->sourceEpisodeId;
        }
        $this->holdMembersOf(array_keys($sources));
        $this->moveViewingIdentity($videos, $retainedEpisodeIds, $mergedEpisodes);
        $mapping = new WatchedMarkMapping($this->marks->findByEpisodeIds(array_values($sources)), $videos, $retainedEpisodeIds, $mergedEpisodes);
        foreach ($mapping->removedMarks as $mark) {
            $this->marks->delete($mark);
        }
        foreach ($mapping->marks as $mark) {
            $this->marks->save($mark);
        }
    }

    /**
     * Locks the members whose marks move, as ViewingMemberLock does for one: a new mark locks its
     * member through the foreign key, and an account deletion that holds the member would then wait
     * for the rows this move holds.
     *
     * @param list<string> $episodeIds
     */
    private function holdMembersOf(array $episodeIds): void
    {
        $this->connection->executeQuery(
            'SELECT id FROM users WHERE id IN (SELECT user_id FROM watched_marks WHERE episode_id IN (?)) ORDER BY id FOR KEY SHARE',
            [$episodeIds],
            [ArrayParameterType::STRING],
        )->free();
    }

    /**
     * @param list<WatchedMarkVideoMove> $videos
     * @param list<Uuid> $retainedEpisodeIds
     * @param list<WatchedMarkEpisodeMerge> $mergedEpisodes
     */
    private function moveViewingIdentity(array $videos, array $retainedEpisodeIds, array $mergedEpisodes): void
    {
        $targets = [];
        $byVideo = [];
        foreach ($videos as $video) {
            foreach ($video->beforeEpisodeIds as $source) {
                $id = $source->toString();
                $targets[$id] ??= [];
                $byVideo[$video->videoId->toString()][$id] ??= [];
                foreach ($video->afterEpisodeIds as $target) {
                    $targets[$id][$target->toString()] = $target->toString();
                    $byVideo[$video->videoId->toString()][$id][$target->toString()] = $target->toString();
                }
            }
        }
        $merged = [];
        foreach ($mergedEpisodes as $merge) {
            $source = $merge->sourceEpisodeId->toString();
            $targets[$source] = [$merge->targetEpisodeId->toString()];
            $merged[$source] = $merge->targetEpisodeId->toString();
        }
        if ($targets === []) {
            return;
        }
        $retained = array_fill_keys(array_map(static fn (Uuid $id): string => $id->toString(), $retainedEpisodeIds), true);
        $sources = array_keys($targets);
        // Lock scalar snapshots in file order; ORM-managed rows would retain identities from before the remap.
        $origins = $this->connection->fetchAllAssociative(
            'SELECT id, video_id, origin_placement_id, origin_episode_id FROM resume_positions WHERE origin_episode_id IN (?) ORDER BY video_id, user_id FOR UPDATE',
            [$sources], [ArrayParameterType::STRING],
        );
        foreach ($origins as $origin) {
            $source = $origin['origin_episode_id'];
            $choices = isset($merged[$source]) ? [$merged[$source]] : ($byVideo[$origin['video_id']][$source] ?? [$source]);
            $target = in_array($source, $choices, true) ? $source : (count($choices) === 1 ? array_values($choices)[0] : null);
            if ($target !== null && $origin['origin_placement_id'] !== null) {
                $valid = $this->connection->fetchOne(<<<'SQL'
                    SELECT link.episode_id FROM video_placement_episode link
                    JOIN video_placements p ON p.id = link.placement_id
                    JOIN tv_episodes e ON e.id = link.episode_id AND e.series_id = p.series_id AND e.retired = FALSE
                    WHERE p.id = ? AND p.video_id = ? AND link.episode_id = ? AND p.extra_kind IS NULL
                    SQL, [$origin['origin_placement_id'], $origin['video_id'], $target]);
                if ($valid === false) {
                    $target = null;
                }
            } else {
                $target = null;
            }
            $this->connection->executeStatement(
                'UPDATE resume_positions SET origin_episode_id = ?, origin_placement_id = ? WHERE id = ?',
                [$target, $target === null ? null : $origin['origin_placement_id'], $origin['id']],
            );
        }
        // Use the same snapshot-and-lock strategy for series anchors until the placement transaction commits.
        $anchors = $this->connection->fetchAllAssociative(
            'SELECT id, series_id, completed_episode_id FROM series_viewing_progress WHERE completed_episode_id IN (?) ORDER BY series_id, user_id FOR UPDATE',
            [$sources], [ArrayParameterType::STRING],
        );
        foreach ($anchors as $anchor) {
            $source = $anchor['completed_episode_id'];
            $choices = $targets[$source];
            $target = isset($retained[$source]) && !isset($merged[$source]) ? $source : (count($choices) === 1 ? array_values($choices)[0] : null);
            if ($target !== null && $this->connection->fetchOne(
                'SELECT id FROM tv_episodes WHERE id = ? AND series_id = ? AND retired = FALSE',
                [$target, $anchor['series_id']],
            ) === false) {
                $target = null;
            }
            $this->connection->executeStatement(
                'UPDATE series_viewing_progress SET completed_episode_id = ?, completed_at = CASE WHEN CAST(? AS UUID) IS NULL THEN NULL ELSE completed_at END WHERE id = ?',
                [$target, $target, $anchor['id']],
            );
        }
    }
}

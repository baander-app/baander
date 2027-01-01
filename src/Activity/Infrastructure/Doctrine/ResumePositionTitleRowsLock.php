<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleRowsLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the resume positions of the files and those that began with one of the movies or episodes, by file and
 * member, the order in which a mark clears those of several files and a correction moves them. A position
 * belongs to its file: a member who watches it as a title of another library holds that title, not the one
 * that goes.
 *
 * SQL because DQL has no UNION, which lets each column use its own index.
 */
final readonly class ResumePositionTitleRowsLock implements TitleRowsLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockRows(DeletedTitles $titles): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock the resume positions of a title inside the transaction that deletes it.');
        }
        if ($titles->movies === [] && $titles->episodes === [] && $titles->videos === []) {
            return;
        }

        $ids = static fn (array $titles): array => array_map(static fn (Uuid $title): string => $title->toString(), $titles);
        $this->connection->executeQuery(
            <<<'SQL'
                SELECT stored.id FROM resume_positions stored
                WHERE stored.id IN (
                    SELECT watched.id FROM resume_positions watched WHERE watched.video_id IN (:videos)
                    UNION SELECT begun.id FROM resume_positions begun WHERE begun.origin_movie_id IN (:movies)
                    UNION SELECT begun.id FROM resume_positions begun WHERE begun.origin_episode_id IN (:episodes)
                    UNION SELECT begun.id FROM resume_positions begun JOIN video_placements placement ON placement.id = begun.origin_placement_id
                        WHERE placement.movie_id IN (:movies)
                    UNION SELECT begun.id FROM resume_positions begun JOIN video_placement_episode link ON link.placement_id = begun.origin_placement_id
                        WHERE link.episode_id IN (:episodes)
                )
                ORDER BY stored.video_id, stored.user_id
                FOR UPDATE OF stored
                SQL,
            ['videos' => $ids($titles->videos), 'movies' => $ids($titles->movies), 'episodes' => $ids($titles->episodes)],
            ['videos' => ArrayParameterType::STRING, 'movies' => ArrayParameterType::STRING, 'episodes' => ArrayParameterType::STRING],
        )->free();
    }
}

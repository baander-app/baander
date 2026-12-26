<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Port\AlbumActivityMergePortInterface;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\RatingKind;
use App\Activity\Infrastructure\Doctrine\Entity\MediaActivityEntity;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\UniqueConflictRetry;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AlbumActivityMerge implements AlbumActivityMergePortInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LoveStore $loves,
        private RatingStore $ratings,
    ) {
    }

    #[\Override]
    public function lock(Uuid $source, array $folds): void
    {
        $duplicates = array_map(static fn (array $fold): string => $fold[0]->toString(), $folds);
        $kept = array_map(static fn (array $fold): string => $fold[1]->toString(), $folds);
        // The album move's plays, and each fold's: the plays of either song of every user who
        // played a duplicate, as foldSong() locks them. SQL, because DQL locks no row with a
        // subquery's filter.
        $this->entityManager->getConnection()->executeQuery(
            <<<'SQL'
                SELECT activity.id FROM media_activities activity
                WHERE activity.album_id = :source
                   OR (activity.song_id IN (:songs)
                       AND activity.user_id IN (SELECT listener.user_id FROM media_activities listener WHERE listener.song_id IN (:duplicates)))
                ORDER BY activity.id
                FOR UPDATE OF activity
                SQL,
            ['source' => $source->toString(), 'songs' => [...$duplicates, ...$kept], 'duplicates' => $duplicates],
            ['songs' => ArrayParameterType::STRING, 'duplicates' => ArrayParameterType::STRING],
        )->free();
        $copies = array_map(static fn (array $fold): Uuid => $fold[0], $folds);
        $this->loves->lock(LoveKind::Song, $copies);
        $this->loves->lock(LoveKind::Album, [$source]);
        $this->ratings->lock(RatingKind::Song, $copies);
        $this->ratings->lock(RatingKind::Album, [$source]);
    }

    #[\Override]
    public function merge(Uuid $source, Uuid $target): void
    {
        // The activity's own updated time stays: nothing the listener did changed.
        $this->entityManager
            ->createQuery('UPDATE ' . MediaActivityEntity::class . ' activity SET activity.album = :target WHERE activity.album = :source')
            ->setParameter('source', $source)
            ->setParameter('target', $target)
            ->execute();
        $this->loves->move(LoveKind::Album, $source, $target);
        $this->ratings->move(RatingKind::Album, $source, $target);
        // Reading the album's ID does not load a lazy album.
        $this->release(static fn (MediaActivityEntity $activity): bool => $activity->getAlbum()?->getId()->equals($source) === true);
    }

    #[\Override]
    public function foldSong(Uuid $duplicate, Uuid $kept): void
    {
        UniqueConflictRetry::run(
            $this->entityManager->getConnection(),
            'uniq_media_activities_user_id_song_id',
            static fn (Connection $connection) => self::foldPlays($connection, $duplicate, $kept),
        );
        $this->loves->move(LoveKind::Song, $duplicate, $kept);
        $this->ratings->move(RatingKind::Song, $duplicate, $kept);

        // A play of either song the manager holds would otherwise be handed back as it was before
        // the statements, by a find of its ID and by the repository's lookup of a user's play of
        // a song, and a save of it would write its old count and song back.
        $this->release(static fn (MediaActivityEntity $activity): bool => ($activity->getSong()?->getId() ?? null) |> (
            static fn (?Uuid $song): bool => $song !== null && ($song->equals($duplicate) || $song->equals($kept))
        ));
    }

    /**
     * Leaves every user who played the duplicate one row, of the kept song. The rows of both songs
     * of these users are locked first, in ID order: a play being recorded holds its row, so the lock
     * waits for it, and the next statement, which reads after the lock, counts it. The caller holds
     * the duplicate FOR UPDATE, so no first play of it is stored any more. A first play of the kept
     * song that another session has not committed makes the update fail on the unique index, and the
     * next attempt adds to it. SQL, because DQL locks no row with a subquery's filter and has
     * neither window functions nor a data-modifying WITH.
     */
    private static function foldPlays(Connection $connection, Uuid $duplicate, Uuid $kept): void
    {
        $plays = $connection->executeQuery(
            <<<'SQL'
                SELECT activity.id FROM media_activities activity
                WHERE activity.song_id IN (:duplicate, :kept)
                  AND activity.user_id IN (SELECT listener.user_id FROM media_activities listener WHERE listener.song_id = :duplicate)
                ORDER BY activity.id
                FOR UPDATE OF activity
                SQL,
            ['duplicate' => $duplicate->toString(), 'kept' => $kept->toString()],
        )->fetchFirstColumn();

        if ($plays === []) {
            return;
        }
        // Per user, the row that stays is the kept song's, else the duplicate's, and it takes the sum
        // of the counts, the latest last play with its platform and player and the latest change; the
        // other row goes. The created time stays the row's own.
        $connection->executeStatement(
            <<<'SQL'
                WITH plays AS (
                    SELECT id, user_id, play_count, last_played_at, last_platform, last_player, updated_at,
                        row_number() OVER (PARTITION BY user_id ORDER BY song_id = :kept DESC) AS place
                    FROM media_activities
                    WHERE id IN (:plays)
                ),
                latest AS (
                    SELECT DISTINCT ON (user_id) user_id, last_played_at, last_platform, last_player
                    FROM plays
                    ORDER BY user_id, last_played_at DESC NULLS LAST, id
                ),
                totals AS (
                    SELECT user_id, sum(play_count) AS play_count, max(updated_at) AS updated_at
                    FROM plays
                    GROUP BY user_id
                ),
                dropped AS (
                    DELETE FROM media_activities WHERE id IN (SELECT id FROM plays WHERE place > 1)
                )
                UPDATE media_activities activity
                SET song_id = :kept, play_count = totals.play_count,
                    last_played_at = latest.last_played_at, last_platform = latest.last_platform, last_player = latest.last_player,
                    updated_at = totals.updated_at
                FROM plays survivor
                JOIN totals ON totals.user_id = survivor.user_id
                JOIN latest ON latest.user_id = survivor.user_id
                WHERE activity.id = survivor.id AND survivor.place = 1
                SQL,
            ['kept' => $kept->toString(), 'plays' => $plays],
            ['plays' => ArrayParameterType::STRING],
        );
    }

    /**
     * The activities this manager holds that the statement changed no longer match their rows, or
     * their rows are gone; nothing refers to an activity. One still to be loaded reads its row as
     * the statement left it.
     *
     * @param \Closure(MediaActivityEntity): bool $changed
     */
    private function release(\Closure $changed): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();
        foreach ($unitOfWork->getIdentityMap()[MediaActivityEntity::class] ?? [] as $activity) {
            if ($activity instanceof MediaActivityEntity
                && !$unitOfWork->isUninitializedObject($activity)
                && $changed($activity)) {
                $this->entityManager->detach($activity);
            }
        }
    }
}

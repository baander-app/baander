<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine\Repository;

use App\Activity\Application\Exception\MemberGoneException;
use App\Activity\Application\Port\SongPlayRowsInterface;
use App\Activity\Domain\Model\MediaActivity;
use App\Activity\Domain\Repository\MediaActivityRepositoryInterface;
use App\Activity\Infrastructure\Doctrine\Entity\MediaActivityEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\AlbumEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\ArtistEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\MovieEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\SongEntity;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\ConstraintViolation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

/**
 * Pure domain repository for media activities.
 */
final class MediaActivityRepository implements MediaActivityRepositoryInterface, SongPlayRowsInterface
{
    /**
     * SQL, because DQL has no INSERT. Under READ COMMITTED an insert that meets another session's
     * uncommitted row of the user and song waits for that session and stores nothing if it commits.
     *
     * The album is locked before the row exists. Its foreign key would take the same lock, but
     * possibly after the song's, and an album merge holds the album when it comes to lock the song.
     */
    private const string INSERT_UNLESS_STORED = <<<'SQL'
        INSERT INTO media_activities (id, public_id, user_id, activity_type, song_id, album_id, artist_id, movie_id,
            play_count, last_played_at, last_platform, last_player, recent_play_ids, created_at, updated_at)
        VALUES (:id, :publicId, :user, :type, :song,
            CASE WHEN CAST(:album AS uuid) IS NOT NULL THEN COALESCE(
                (SELECT album.id FROM albums album WHERE album.id = :album FOR KEY SHARE),
                (SELECT song.album_id FROM songs song WHERE song.id = :song)
            ) END,
            (SELECT artist.id FROM artists artist WHERE artist.id = :artist),
            (SELECT movie.id FROM movies movie WHERE movie.id = :movie),
            :plays, :lastPlayedAt, :platform, :player, :playIds, :createdAt, :updatedAt)
        ON CONFLICT (user_id, song_id) DO NOTHING
        SQL;

    private const int INSERT_ATTEMPTS = 3;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(MediaActivity $activity): void
    {
        $entity = $this->findEntityOrCreate($activity);
        $this->syncToEntity($activity, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function findByUuid(Uuid $uuid): ?MediaActivity
    {
        $entity = $this->entityManager->createQuery(
            'SELECT activity FROM ' . MediaActivityEntity::class . ' activity WHERE activity.id = :id',
        )
            ->setParameter('id', $uuid, 'uuid')
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByPublicId(PublicId $publicId): ?MediaActivity
    {
        $entity = $this->entityManager
            ->getRepository(MediaActivityEntity::class)
            ->findOneBy(['publicId' => $publicId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    /**
     * @return MediaActivity[]
     */
    public function findByUser(Uuid $userId, int $limit = 50, int $offset = 0): array
    {
        $entities = $this->entityManager
            ->getRepository(MediaActivityEntity::class)
            ->createQueryBuilder('a')
            ->where('a.user = :userId')
            ->andWhere('a.lastPlayedAt IS NOT NULL')
            ->setParameter('userId', $userId)
            ->orderBy('a.lastPlayedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->setFirstResult($offset)
            ->getQuery()
            ->getResult();

        return array_map(fn (MediaActivityEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function countByUser(Uuid $userId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(MediaActivityEntity::class, 'a')
            ->where('a.user = :userId')
            ->andWhere('a.lastPlayedAt IS NOT NULL')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findForSong(Uuid $userId, Uuid $songId): ?MediaActivity
    {
        $entity = $this->entityManager
            ->getRepository(MediaActivityEntity::class)
            ->findOneBy(['user' => $userId, 'song' => $songId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    #[\Override]
    public function lock(Uuid $song, array $members): array
    {
        if (count($members) > 1) {
            $this->holdSong($song);
        }
        /** @var list<MediaActivityEntity> $entities */
        $entities = $this->entityManager->createQuery(
            'SELECT activity FROM ' . MediaActivityEntity::class . ' activity
             WHERE activity.song = :song AND activity.user IN (:members)
             ORDER BY activity.id',
        )
            ->setParameter('song', $song, 'uuid')
            ->setParameter('members', array_map(static fn (Uuid $id): string => $id->toString(), $members))
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        $activities = [];
        foreach ($entities as $entity) {
            $activities[$entity->getUser()->getId()->toString()] = $this->toDomain($entity);
        }

        return $activities;
    }

    /**
     * With the rows of some members held, the first play of another one takes the song through its foreign key.
     * A deletion or a merge holds the album and the song by then and waits for the held rows, so both come first
     * here, in its order. SQL because DQL has no FOR KEY SHARE, the mode of that check.
     */
    private function holdSong(Uuid $song): void
    {
        $connection = $this->entityManager->getConnection();
        foreach ([
            'SELECT 1 FROM albums WHERE id = (SELECT album_id FROM songs WHERE id = :song) FOR KEY SHARE',
            'SELECT 1 FROM songs WHERE id = :song FOR KEY SHARE',
        ] as $locking) {
            $connection->executeQuery($locking, ['song' => $song->toString()])->free();
        }
    }

    #[\Override]
    public function insertUnlessStored(MediaActivity $play): ?MediaActivity
    {
        $connection = $this->entityManager->getConnection();
        for ($attempt = 1; ; ++$attempt) {
            try {
                // A savepoint inside the caller's transaction, which the violation leaves usable.
                $inserted = $connection->transactional(static fn (Connection $connection): int|string => $connection->executeStatement(
                    self::INSERT_UNLESS_STORED,
                    [
                        'id' => $play->getId()->toString(),
                        'publicId' => $play->getPublicId()->toString(),
                        'user' => $play->getUserId()->toString(),
                        'type' => $play->getActivityType(),
                        'song' => $play->getSongId()?->toString(),
                        'album' => $play->getAlbumId()?->toString(),
                        'artist' => $play->getArtistId()?->toString(),
                        'movie' => $play->getMovieId()?->toString(),
                        'plays' => $play->getPlayCount(),
                        'lastPlayedAt' => $play->getLastPlayedAt(),
                        'platform' => $play->getLastPlatform(),
                        'player' => $play->getLastPlayer(),
                        'playIds' => $play->getRecentPlayIds(),
                        'createdAt' => $play->getCreatedAt(),
                        'updatedAt' => $play->getUpdatedAt(),
                    ],
                    [
                        'plays' => Types::INTEGER,
                        'lastPlayedAt' => Types::DATETIME_IMMUTABLE,
                        'playIds' => Types::JSON,
                        'createdAt' => Types::DATETIME_IMMUTABLE,
                        'updatedAt' => Types::DATETIME_IMMUTABLE,
                    ],
                ));

                return (int) $inserted === 1 ? $this->findByUuid($play->getId()) : null;
            } catch (ForeignKeyConstraintViolationException $violation) {
                if (ConstraintViolation::names($violation, 'fk_media_activities_user_id')) {
                    throw new MemberGoneException($violation);
                }
                if (ConstraintViolation::names($violation, 'fk_media_activities_song_id')) {
                    throw new NotFoundException('The song does not exist.', previous: $violation);
                }
                // The album, artist or movie went after the statement read it; the next attempt reads it as gone.
                if ($attempt === self::INSERT_ATTEMPTS) {
                    throw $violation;
                }
            }
        }
    }

    public function findForMovie(Uuid $userId, Uuid $movieId): ?MediaActivity
    {
        $entity = $this->entityManager->createQuery(
            'SELECT activity FROM ' . MediaActivityEntity::class . ' activity
             WHERE activity.user = :member AND activity.movie = :movie
             ORDER BY activity.createdAt, activity.id',
        )
            ->setParameter('member', $userId, 'uuid')
            ->setParameter('movie', $movieId, 'uuid')
            ->setHint(Query::HINT_REFRESH, true)
            ->setMaxResults(1)
            ->getOneOrNullResult();

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    /**
     * @return MediaActivity[]
     */
    public function getRecentlyPlayed(Uuid $userId, int $limit = 20): array
    {
        $entities = $this->entityManager
            ->getRepository(MediaActivityEntity::class)
            ->createQueryBuilder('a')
            ->where('a.user = :userId')
            ->andWhere('a.lastPlayedAt IS NOT NULL')
            ->setParameter('userId', $userId)
            ->orderBy('a.lastPlayedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(fn (MediaActivityEntity $entity) => $this->toDomain($entity), $entities);
    }

    public function getAllListeningHistories(): array
    {
        $sql = <<<SQL
            SELECT
                u.id AS user_id,
                ma.song_id,
                ma.play_count
            FROM media_activities ma
            INNER JOIN users u ON u.id = ma.user_id
            WHERE ma.song_id IS NOT NULL
              AND ma.play_count > 0
            ORDER BY u.id, ma.play_count DESC
        SQL;

        $stmt = $this->entityManager->getConnection()->prepare($sql);
        $result = $stmt->executeQuery();

        $histories = [];
        while ($row = $result->fetchAssociative()) {
            $userId = $row['user_id'];
            $songId = $row['song_id'];
            $playCount = (int) $row['play_count'];

            if (!isset($histories[$userId])) {
                $histories[$userId] = [];
            }
            $histories[$userId][$songId] = $playCount;
        }

        return $histories;
    }

    // --- Internal ---

    private function toDomain(MediaActivityEntity $entity): MediaActivity
    {
        return MediaActivity::reconstitute(
            $entity->getId(),
            $entity->getPublicId(),
            $entity->getUser()->getId(),
            $entity->getActivityType(),
            $entity->getSong()?->getId(),
            $entity->getAlbum()?->getId(),
            $entity->getArtist()?->getId(),
            $entity->getMovie()?->getId(),
            $entity->getPlayCount() ?? 0,
            $entity->getLastPlayedAt(),
            $entity->getLastPlatform(),
            $entity->getLastPlayer(),
            $entity->getCreatedAt(),
            $entity->getUpdatedAt(),
            $entity->getRecentPlayIds(),
        );
    }

    private function findEntityOrCreate(MediaActivity $activity): MediaActivityEntity
    {
        $existing = $this->entityManager
            ->getRepository(MediaActivityEntity::class)
            ->find($activity->getId());

        if ($existing !== null) {
            return $existing;
        }

        $userEntity = $this->entityManager
            ->getRepository(UserEntity::class)
            ->find($activity->getUserId());

        if ($userEntity === null) {
            throw new \RuntimeException(sprintf('User with id "%s" not found.', $activity->getUserId()->toString()));
        }

        $entity = new MediaActivityEntity(
            $activity->getPublicId(),
            $userEntity,
            $activity->getActivityType(),
            id: $activity->getId(),
        );

        // Set optional FKs
        $this->setOptionalRelation($entity, 'setSong', SongEntity::class, $activity->getSongId());
        $this->setOptionalRelation($entity, 'setAlbum', AlbumEntity::class, $activity->getAlbumId());
        $this->setOptionalRelation($entity, 'setArtist', ArtistEntity::class, $activity->getArtistId());
        $this->setOptionalRelation($entity, 'setMovie', MovieEntity::class, $activity->getMovieId());

        return $entity;
    }

    private function syncToEntity(MediaActivity $activity, MediaActivityEntity $entity): void
    {
        $entity->setActivityType($activity->getActivityType());

        $entity->setPlays($activity->getPlayCount(), $activity->getLastPlayedAt());
        $entity->setLastPlatform($activity->getLastPlatform());
        $entity->setLastPlayer($activity->getLastPlayer());
        $entity->setRecentPlayIds($activity->getRecentPlayIds());

        // Update optional FKs
        $this->setOptionalRelation($entity, 'setSong', SongEntity::class, $activity->getSongId());
        $this->setOptionalRelation($entity, 'setAlbum', AlbumEntity::class, $activity->getAlbumId());
        $this->setOptionalRelation($entity, 'setArtist', ArtistEntity::class, $activity->getArtistId());
        $this->setOptionalRelation($entity, 'setMovie', MovieEntity::class, $activity->getMovieId());
    }

    /**
     * Resolve an optional FK relation and call the entity setter.
     *
     * @param class-string $entityClass
     */
    private function setOptionalRelation(
        MediaActivityEntity $entity,
        string $setter,
        string $entityClass,
        ?Uuid $id,
    ): void {
        if ($id === null) {
            $entity->$setter(null);

            return;
        }

        $related = $this->entityManager
            ->getRepository($entityClass)
            ->find($id);

        $entity->$setter($related);
    }
}

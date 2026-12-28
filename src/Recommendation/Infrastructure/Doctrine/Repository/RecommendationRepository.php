<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine\Repository;

use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Recommendation\Domain\Model\Recommendation;
use App\Recommendation\Domain\Repository\RecommendationRepositoryInterface;
use App\Recommendation\Domain\ValueObject\RecommendationOrigin;
use App\Recommendation\Infrastructure\Doctrine\Entity\RecommendationEntity;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use RuntimeException;

final class RecommendationRepository implements RecommendationRepositoryInterface
{
    /**
     * Seed of hashtextextended(<user id>, seed) for the lock that serializes a user's member
     * writes. Its own seed keeps it apart from the application's other advisory locks; a hash
     * collision only makes unrelated work wait.
     */
    private const int MEMBER_RECOMMENDATIONS_LOCK_SEED = 20261125151723;

    /** How many rows of one reason a member's page takes from one source. */
    private const int PER_REASON = 5;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function save(Recommendation $recommendation): void
    {
        $entity = $this->findEntityOrCreate($recommendation);
        $this->syncToEntity($recommendation, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function saveMany(array $recommendations): void
    {
        foreach ($recommendations as $recommendation) {
            $entity = $this->findEntityOrCreate($recommendation);
            $this->syncToEntity($recommendation, $entity);
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();
    }

    public function insertUnlessStored(Recommendation $recommendation): bool
    {
        // SQL because DQL has no INSERT, and a flush that meets the unique key fails and closes
        // the entity manager. Generation runs and a member's API write both insert here without
        // a common lock, so the conflict target, uniq_recommendations_source_target_name_user_id,
        // decides between them: under READ COMMITTED an insert that meets an uncommitted row
        // waits for its transaction and stores nothing if that commits. The index's
        // NULLS NOT DISTINCT makes rows of no user conflict as well.
        $inserted = $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO recommendations (id, public_id, user_id, name, source_type, source_id, target_type, target_id, score, "position", origin, created_at, updated_at)
                VALUES (:id, :publicId, :userId, :name, :sourceType, :sourceId, :targetType, :targetId, :score, :position, :origin, :createdAt, :updatedAt)
                ON CONFLICT (source_type, source_id, target_type, target_id, name, user_id) DO NOTHING
                SQL,
            [
                'id' => $recommendation->getId()->toString(),
                'publicId' => $recommendation->getPublicId()->toString(),
                'userId' => $recommendation->getUserId()?->toString(),
                'name' => $recommendation->getName(),
                'sourceType' => (string) $recommendation->getSourceType(),
                'sourceId' => $recommendation->getSourceId(),
                'targetType' => (string) $recommendation->getTargetType(),
                'targetId' => $recommendation->getTargetId(),
                'score' => $recommendation->getScore(),
                'position' => $recommendation->getPosition(),
                'origin' => $recommendation->getOrigin()->value,
                'createdAt' => $recommendation->getCreatedAt(),
                'updatedAt' => $recommendation->getUpdatedAt(),
            ],
            [
                'score' => Types::FLOAT,
                'position' => Types::INTEGER,
                'createdAt' => Types::DATETIME_IMMUTABLE,
                'updatedAt' => Types::DATETIME_IMMUTABLE,
            ],
        );

        return $inserted === 1;
    }

    public function findByPublicId(PublicId $publicId): ?Recommendation
    {
        $entity = $this->entityManager->getRepository(RecommendationEntity::class)->findOneBy(['publicId' => $publicId]);
        return $entity === null ? null : $this->toDomain($entity);
    }

    public function findByUuid(Uuid $uuid): ?Recommendation
    {
        $entity = $this->entityManager
            ->getRepository(RecommendationEntity::class)
            ->find($uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function lockMemberRecommendations(Uuid $userId): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            // Outside a transaction the lock would end with its own statement and serialize nothing.
            throw new \LogicException('Lock a user\'s member recommendations inside the transaction that writes one.');
        }

        // SQL because DQL has no advisory lock. Not a row lock on the user: sign-in takes
        // FOR NO KEY UPDATE on the user row, and a write must not queue behind it.
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:user, ' . self::MEMBER_RECOMMENDATIONS_LOCK_SEED . '))',
            ['user' => $userId->toString()],
        )->free();
    }

    public function countWrittenByMember(Uuid $userId): int
    {
        // A statement of its own after the lock: under READ COMMITTED it sees what the lock's
        // previous holder committed. The origin is a literal, not a parameter, so even a generic
        // plan can prove the predicate of idx_recommendations_user_id_member, which holds only
        // member rows; the count never reads the generator's rows for the user.
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(r.id)')
            ->from(RecommendationEntity::class, 'r')
            ->where('IDENTITY(r.user) = :user')
            ->andWhere(self::origin(RecommendationOrigin::Member))
            ->setParameter('user', $userId, 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findBySource(string $sourceType, string $sourceId, ?Uuid $viewerId, string $name = 'default', int $limit = 100): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(RecommendationEntity::class, 'r')
            ->where('r.sourceType = :sourceType')
            ->andWhere('r.sourceId = :sourceId')
            ->andWhere('r.name = :name')
            ->setParameter('sourceType', $sourceType)
            ->setParameter('sourceId', $sourceId)
            ->setParameter('name', $name);

        return $this->bestFirst($query, $viewerId, $limit);
    }

    public function findTargeting(string $targetType, string $targetId, ?Uuid $viewerId, int $limit = 100): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(RecommendationEntity::class, 'r')
            ->where('r.targetType = :targetType')
            ->andWhere('r.targetId = :targetId')
            ->setParameter('targetType', $targetType)
            ->setParameter('targetId', $targetId);

        return $this->bestFirst($query, $viewerId, $limit);
    }

    /**
     * The viewer's rows and the global rows, filtered before the limit, so another user's rows
     * cannot fill the page; a null viewer reads every user's rows.
     *
     * @return list<Recommendation>
     */
    private function bestFirst(QueryBuilder $query, ?Uuid $viewerId, int $limit): array
    {
        if ($viewerId !== null) {
            $query->andWhere('(IDENTITY(r.user) = :viewer OR r.user IS NULL)')->setParameter('viewer', $viewerId, 'uuid');
        }

        /** @var list<RecommendationEntity> $entities */
        $entities = $query->orderBy('r.score', 'DESC')->setMaxResults($limit)->getQuery()->getResult();

        return array_map($this->toDomain(...), $entities);
    }

    public function findForUser(Uuid $userId, int $limit = 50, bool $administrator = false): array
    {
        $readable = $administrator ? '' : 'JOIN user_library_access access ON access.library_id = album.library_id AND access.user_id = :user';
        $readableTarget = $administrator ? '' : <<<SQL
            AND (target_type <> 'song' OR EXISTS (
                SELECT 1 FROM songs song JOIN albums album ON album.id = song.album_id $readable
                WHERE song.id = CAST(target_id AS uuid)
            ))
            SQL;
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            <<<SQL
                WITH played AS (
                    SELECT DISTINCT ON (song.album_id) song.id, activity.last_played_at
                    FROM media_activities activity
                    JOIN songs song ON song.id = activity.song_id
                    JOIN albums album ON album.id = song.album_id
                    $readable
                    WHERE activity.user_id = :user AND activity.last_played_at IS NOT NULL
                    ORDER BY song.album_id, activity.last_played_at DESC, song.id
                ), added AS (
                    SELECT album.id, album.created_at FROM albums album $readable
                    ORDER BY album.created_at DESC, album.id LIMIT :limit
                ), starts AS (
                    (SELECT source_type, source_id, FALSE AS filler, ROW_NUMBER() OVER (ORDER BY MAX(score) DESC, source_id) AS place
                     FROM recommendations WHERE user_id = :user AND origin = 'member' GROUP BY source_type, source_id)
                    UNION ALL
                    (SELECT 'song', CAST(id AS text), FALSE, ROW_NUMBER() OVER (ORDER BY last_played_at DESC, id) FROM played)
                    UNION ALL
                    (SELECT 'song', CAST(first.id AS text), TRUE, ROW_NUMBER() OVER (ORDER BY added.created_at DESC, added.id)
                     FROM added
                     CROSS JOIN LATERAL (
                         SELECT id FROM songs WHERE album_id = added.id ORDER BY disc NULLS FIRST, track NULLS LAST, id LIMIT 1
                     ) first)
                ), sources AS (
                    SELECT source_type, source_id, MIN(CASE WHEN filler THEN 1 ELSE 0 END) AS filler, MIN(place) AS place
                    FROM starts GROUP BY source_type, source_id
                    ORDER BY filler, place, source_id LIMIT :limit
                )
                SELECT related.id
                FROM sources
                CROSS JOIN LATERAL (
                    SELECT id, name, score, ROW_NUMBER() OVER (PARTITION BY name ORDER BY score DESC, "position" NULLS LAST, id) AS place
                    FROM recommendations
                    WHERE source_type = sources.source_type AND source_id = sources.source_id AND (user_id = :user OR user_id IS NULL)
                    $readableTarget
                ) related
                WHERE related.place <= :perReason
                ORDER BY sources.filler, sources.place, sources.source_id, related.place, related.score DESC, related.name, related.id
                LIMIT :limit
                SQL,
            ['user' => $userId->toString(), 'limit' => min($limit, 200), 'perReason' => self::PER_REASON],
            ['limit' => ParameterType::INTEGER, 'perReason' => ParameterType::INTEGER],
        );
        $found = [];
        foreach ($this->entityManager->getRepository(RecommendationEntity::class)->findBy(['id' => array_map(Uuid::fromString(...), $ids)]) as $entity) {
            $found[$entity->getId()->toString()] = $this->toDomain($entity);
        }

        return array_map(static fn (string $id): ?Recommendation => $found[$id] ?? null, $ids)
            |> array_filter(...)
            |> array_values(...);
    }

    public function deleteBySource(string $sourceType, string $sourceId, ?Uuid $actorId = null): void
    {
        $query = $this->deleteOfSource($sourceType, $sourceId);
        if ($actorId !== null) {
            $query->andWhere('r.user = :actor')
                ->andWhere(self::origin(RecommendationOrigin::Member))
                ->setParameter('actor', $actorId);
        }
        $query->getQuery()->execute();
    }

    public function deleteGeneratedBySource(string $sourceType, string $sourceId, ?Uuid $userId, array $sharedNames): void
    {
        $shared = 'r.user IS NULL AND r.name IN (:sharedNames)';
        $query = $this->deleteOfSource($sourceType, $sourceId)
            ->andWhere(self::origin(RecommendationOrigin::Generator))
            ->setParameter('sharedNames', $sharedNames);
        if ($userId === null) {
            $query->andWhere($shared);
        } else {
            $query->andWhere('r.user = :user OR (' . $shared . ')')->setParameter('user', $userId);
        }
        $query->getQuery()->execute();
    }

    private function deleteOfSource(string $sourceType, string $sourceId): QueryBuilder
    {
        return $this->entityManager->getRepository(RecommendationEntity::class)
            ->createQueryBuilder('r')
            ->delete()
            ->where('r.sourceType = :sourceType')
            ->andWhere('r.sourceId = :sourceId')
            ->setParameter('sourceType', $sourceType)
            ->setParameter('sourceId', $sourceId);
    }

    /** The origin as a literal, not a parameter, so even a generic plan can prove a partial index's predicate. */
    private static function origin(RecommendationOrigin $origin): string
    {
        return sprintf("r.origin = '%s'", $origin->value);
    }

    public function delete(Recommendation $recommendation): void
    {
        $entity = $this->entityManager
            ->getRepository(RecommendationEntity::class)
            ->find($recommendation->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function findEntityOrCreate(Recommendation $recommendation): RecommendationEntity
    {
        $existing = $this->entityManager
            ->getRepository(RecommendationEntity::class)
            ->find($recommendation->getId());

        if ($existing !== null) {
            return $existing;
        }

        return new RecommendationEntity(
            (string) $recommendation->getSourceType(),
            $recommendation->getSourceId(),
            (string) $recommendation->getTargetType(),
            $recommendation->getTargetId(),
            null,
            $recommendation->getName(),
            $recommendation->getScore(),
            $recommendation->getPosition(),
            $recommendation->getId(),
            $recommendation->getPublicId(),
            $recommendation->getOrigin(),
        );
    }

    private function syncToEntity(Recommendation $recommendation, RecommendationEntity $entity): void
    {
        $entity->setName($recommendation->getName());
        $entity->setScore($recommendation->getScore());
        $entity->setPosition($recommendation->getPosition());

        if ($recommendation->getUserId() !== null) {
            $user = $this->entityManager
                ->getRepository(UserEntity::class)
                ->find($recommendation->getUserId());

            if ($user === null) {
                throw new RuntimeException(sprintf(
                    'User with ID "%s" not found when syncing recommendation.',
                    $recommendation->getUserId()->toString(),
                ));
            }

            $entity->setUser($user);
        } else {
            $entity->setUser(null);
        }
    }

    private function toDomain(RecommendationEntity $entity): Recommendation
    {
        return Recommendation::reconstitute(
            $entity->getId(),
            $entity->getName(),
            $entity->getSourceType(),
            $entity->getSourceId(),
            $entity->getTargetType(),
            $entity->getTargetId(),
            $entity->getScore(),
            $entity->getPosition(),
            $entity->getUser()?->getId(),
            $entity->getCreatedAt(),
            $entity->getUpdatedAt(),
            $entity->getPublicId(),
            $entity->getOrigin(),
        );
    }
}

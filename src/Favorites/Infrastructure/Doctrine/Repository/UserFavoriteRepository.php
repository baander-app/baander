<?php

declare(strict_types=1);

namespace App\Favorites\Infrastructure\Doctrine\Repository;

use App\Favorites\Domain\Model\UserFavorite;
use App\Favorites\Domain\Model\UserFavoriteState;
use App\Favorites\Domain\Repository\UserFavoriteRepositoryInterface;
use App\Favorites\Domain\ValueObject\FavoriteType;
use App\Favorites\Infrastructure\Doctrine\Entity\UserFavoriteEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

final class UserFavoriteRepository implements UserFavoriteRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function insertUnlessStored(UserFavorite $favorite): bool
    {
        // SQL because DQL has no INSERT, and a flush that meets the unique key fails and closes
        // the entity manager. Two adds of one favorite, and an add of an item that a merge is
        // moving the user's favorite onto, take no common lock, so the conflict target,
        // uniq_user_favorites_user_id_entity_type_entity_public_id, decides between them: under
        // READ COMMITTED an insert that meets an uncommitted row waits for its transaction and
        // stores nothing if that commits. A clash of id or public_id still fails.
        $inserted = $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO user_favorites (id, public_id, user_id, entity_type, entity_public_id, created_at, updated_at)
                VALUES (:id, :publicId, :userId, :entityType, :entityPublicId, :createdAt, :updatedAt)
                ON CONFLICT (user_id, entity_type, entity_public_id) DO NOTHING
                SQL,
            [
                'id' => $favorite->getId()->toString(),
                'publicId' => $favorite->getPublicId()->toString(),
                'userId' => $favorite->getUserId()->toString(),
                'entityType' => $favorite->getEntityType()->value,
                'entityPublicId' => $favorite->getEntityPublicId(),
                'createdAt' => $favorite->getCreatedAt(),
                'updatedAt' => $favorite->getUpdatedAt(),
            ],
            [
                'createdAt' => Types::DATETIME_IMMUTABLE,
                'updatedAt' => Types::DATETIME_IMMUTABLE,
            ],
        );

        return $inserted === 1;
    }

    public function findByUuid(Uuid $uuid): ?UserFavorite
    {
        $entity = $this->entityManager
            ->getRepository(UserFavoriteEntity::class)
            ->find($uuid);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByPublicId(PublicId $publicId): ?UserFavorite
    {
        $entity = $this->entityManager
            ->getRepository(UserFavoriteEntity::class)
            ->findOneBy(['publicId' => $publicId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByUserAndEntity(Uuid $userId, FavoriteType $entityType, string $entityPublicId): ?UserFavorite
    {
        $entity = $this->entityManager
            ->getRepository(UserFavoriteEntity::class)
            ->findOneBy([
                'userId' => $userId,
                'entityType' => $entityType->value,
                'entityPublicId' => $entityPublicId,
            ]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByUser(Uuid $userId, ?FavoriteType $entityType = null, int $limit = 50, int $offset = 0): array
    {
        $criteria = ['userId' => $userId];
        if ($entityType !== null) {
            $criteria['entityType'] = $entityType->value;
        }

        $entities = $this->entityManager
            ->getRepository(UserFavoriteEntity::class)
            ->findBy($criteria, ['createdAt' => 'DESC'], $limit, $offset);

        return array_map(fn(UserFavoriteEntity $e) => $this->toDomain($e), $entities);
    }

    public function countByUser(Uuid $userId, ?FavoriteType $entityType = null): int
    {
        $criteria = ['userId' => $userId];
        if ($entityType !== null) {
            $criteria['entityType'] = $entityType->value;
        }

        return (int) $this->entityManager
            ->getRepository(UserFavoriteEntity::class)
            ->count($criteria);
    }

    public function delete(UserFavorite $favorite): void
    {
        $entity = $this->entityManager
            ->getRepository(UserFavoriteEntity::class)
            ->find($favorite->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function toDomain(UserFavoriteEntity $entity): UserFavorite
    {
        return UserFavorite::reconstitute(new UserFavoriteState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            userId: $entity->getUserId(),
            entityType: FavoriteType::from($entity->getEntityType()),
            entityPublicId: $entity->getEntityPublicId(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        ));
    }
}

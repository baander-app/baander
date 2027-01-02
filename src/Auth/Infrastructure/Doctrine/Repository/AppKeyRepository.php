<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine\Repository;

use App\Auth\Domain\Model\AppKey;
use App\Auth\Domain\Repository\AppKeyRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\AppKeyEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\CommittedWork;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Deletions and the time of last use are DQL statements, which take effect at once and leave the
 * entities of the unit of work as they were read.
 */
final readonly class AppKeyRepository implements AppKeyRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function forUser(Uuid $userId): array
    {
        $entities = $this->entityManager
            ->getRepository(AppKeyEntity::class)
            ->findBy(['userId' => $userId], ['createdAt' => 'DESC', 'id' => 'DESC']);

        return array_map(static fn (AppKeyEntity $entity): AppKey => $entity->toDomain(), $entities);
    }

    public function findByHash(string $hash): ?AppKey
    {
        return $this->entityManager
            ->getRepository(AppKeyEntity::class)
            ->findOneBy(['keyHash' => $hash])
            ?->toDomain();
    }

    public function countForUser(Uuid $userId): int
    {
        return $this->entityManager->getRepository(AppKeyEntity::class)->count(['userId' => $userId]);
    }

    public function add(AppKey $key): void
    {
        $this->entityManager->persist(new AppKeyEntity($key));
        $this->entityManager->flush();
    }

    public function delete(Uuid $userId, PublicId $publicId): bool
    {
        return $this->entityManager
            ->createQuery('DELETE FROM ' . AppKeyEntity::class . ' k WHERE k.userId = :user AND k.publicId = :publicId')
            ->setParameter('user', $userId, 'uuid')
            ->setParameter('publicId', $publicId, 'public_id')
            ->execute() === 1;
    }

    public function deleteAllForUser(Uuid $userId): void
    {
        $this->entityManager
            ->createQuery('DELETE FROM ' . AppKeyEntity::class . ' k WHERE k.userId = :user')
            ->setParameter('user', $userId, 'uuid')
            ->execute();
    }

    public function recordUse(Uuid $id, DateTimeImmutable $at, DateTimeImmutable $staleBefore): void
    {
        $use = $this->entityManager
            ->createQuery('UPDATE ' . AppKeyEntity::class . ' k SET k.lastUsedAt = :at WHERE k.id = :id AND (k.lastUsedAt IS NULL OR k.lastUsedAt < :staleBefore)')
            ->setParameter('at', $at, 'datetime_immutable')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('staleBefore', $staleBefore, 'datetime_immutable');
        CommittedWork::bookkeeping(static fn (): mixed => $use->execute());
    }
}

<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Doctrine\Repository;

use App\Notification\Domain\Model\Notification;
use App\Notification\Domain\Repository\NotificationRepositoryInterface;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Infrastructure\Doctrine\Entity\NotificationEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

final class NotificationRepository implements NotificationRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /** @return EntityRepository<NotificationEntity> */
    private function getEntityRepository(): EntityRepository
    {
        return $this->entityManager->getRepository(NotificationEntity::class);
    }

    public function save(Notification $notification): void
    {
        $entity = new NotificationEntity($notification->getId());
        $entity->setPublicId($notification->getPublicId());
        $entity->setUserId($notification->getUserId());
        $entity->setCategory($notification->getCategory()->value);
        $entity->setEventType($notification->getEventType());
        $entity->setTitle($notification->getTitle());
        $entity->setBody($notification->getBody());
        $entity->setIsRead($notification->isRead());
        $entity->setReferenceData($notification->getReferenceData());
        $entity->setParameters($notification->getParameters());
        $entity->setIsListed($notification->isListed());

        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function findByPublicId(string $publicId): ?Notification
    {
        $entity = $this->getEntityRepository()->findOneBy(['publicId' => PublicId::fromString($publicId)]);
        if ($entity === null) {
            return null;
        }

        return $this->toDomain($entity);
    }

    public function findByUserId(
        Uuid $userId,
        ?NotificationCategory $category = null,
        ?bool $unreadOnly = null,
        ?int $limit = null,
        ?string $cursor = null,
        string $direction = 'desc',
        ?\DateTimeImmutable $since = null,
    ): array {
        $qb = $this->entityManager->createQueryBuilder();
        $qb->select('e')
            ->from(NotificationEntity::class, 'e')
            ->where('e.userId = :userId')
            ->andWhere('e.isListed = true')
            ->setParameter('userId', $userId, 'uuid')
            ->orderBy('e.id', $direction === 'asc' ? 'ASC' : 'DESC');

        if ($since !== null) {
            // Preserve fractions and normalize RFC 3339 offsets beyond PostgreSQL's accepted range.
            $qb->andWhere('e.createdAt > :since')
                ->setParameter(
                    'since',
                    $since->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP'),
                    ParameterType::STRING,
                );
        }

        if ($category !== null) {
            $qb->andWhere('e.category = :category')
                ->setParameter('category', $category->value);
        }

        if ($unreadOnly === true) {
            $qb->andWhere('e.isRead = false');
        }

        if ($cursor !== null) {
            $anchor = $this->getEntityRepository()->findOneBy([
                'publicId' => PublicId::fromString($cursor),
                'userId' => $userId,
            ]);
            if ($anchor === null) {
                return [];
            }
            if ($direction === 'asc') {
                $qb->andWhere('e.id > :cursor');
            } else {
                $qb->andWhere('e.id < :cursor');
            }
            $qb->setParameter('cursor', $anchor->getId(), 'uuid');
        }

        if ($limit !== null) {
            $qb->setMaxResults($limit);
        }

        $entities = $qb->getQuery()->getResult();

        return array_map(fn (NotificationEntity $e) => $this->toDomain($e), $entities);
    }

    public function countUnread(Uuid $userId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(e.id)')
            ->from(NotificationEntity::class, 'e')
            ->where('e.userId = :userId')
            ->andWhere('e.isListed = true')
            ->andWhere('e.isRead = false')
            ->setParameter('userId', $userId, 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function markAsRead(Uuid $id): void
    {
        $entity = $this->getEntityRepository()->find($id);
        if ($entity !== null) {
            $entity->setIsRead(true);
            $this->entityManager->flush();
        }
    }

    public function showInList(string $publicId): void
    {
        $this->entityManager->getConnection()->executeStatement('UPDATE notifications SET listed = TRUE WHERE public_id = :id', ['id' => $publicId]);
    }

    public function markAllAsRead(Uuid $userId): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(NotificationEntity::class, 'e')
            ->set('e.isRead', 'true')
            ->where('e.userId = :userId')
            ->andWhere('e.isRead = false')
            ->setParameter('userId', $userId, 'uuid')
            ->getQuery()
            ->execute();
    }

    public function delete(Notification $notification): void
    {
        $entity = $this->getEntityRepository()->find($notification->getId());
        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function toDomain(NotificationEntity $entity): Notification
    {
        return Notification::reconstitute(
            $entity->getId(),
            $entity->getPublicId(),
            $entity->getUserId(),
            NotificationCategory::from($entity->getCategory()),
            $entity->getEventType(),
            $entity->getTitle(),
            $entity->getBody(),
            $entity->isRead(),
            $entity->getCreatedAt(),
            $entity->getReferenceData(),
            $entity->getParameters(),
            $entity->isListed(),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Radio\Infrastructure\Doctrine\Repository;

use App\Radio\Domain\Model\CountrySubscription\CountrySubscription;
use App\Radio\Domain\Model\CountrySubscription\CountrySubscriptionState;
use App\Radio\Domain\Repository\CountrySubscription\CountrySubscriptionRepositoryInterface;
use App\Radio\Infrastructure\Doctrine\Entity\CountrySubscriptionEntity;
use App\Radio\Infrastructure\Doctrine\Entity\RadioSourceEntity;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

final class CountrySubscriptionDoctrineRepository implements CountrySubscriptionRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function find(Uuid $id): ?CountrySubscription
    {
        $entity = $this->entityManager->find(CountrySubscriptionEntity::class, $id);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    /** @return list<CountrySubscription> */
    public function findByUserId(Uuid $userId): array
    {
        $entities = $this->entityManager
            ->getRepository(CountrySubscriptionEntity::class)
            ->findBy(['userId' => $userId]);

        return array_map($this->toDomain(...), $entities);
    }

    /** @return list<string> */
    public function findSubscribedCountryCodes(): array
    {
        /** @var list<string> $codes */
        $codes = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT s.countryCode')
            ->from(CountrySubscriptionEntity::class, 's')
            ->orderBy('s.countryCode', 'ASC')
            ->getQuery()
            ->getSingleColumnResult();

        return $codes;
    }

    public function findByUserAndSourceAndCountry(Uuid $userId, Uuid $sourceId, string $countryCode): ?CountrySubscription
    {
        $entity = $this->entityManager
            ->getRepository(CountrySubscriptionEntity::class)
            ->findOneBy(['userId' => $userId, 'source' => $sourceId, 'countryCode' => $countryCode]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findBySourceAndCountry(Uuid $sourceId, string $countryCode): array
    {
        $entities = $this->entityManager
            ->getRepository(CountrySubscriptionEntity::class)
            ->findBy(['source' => $sourceId, 'countryCode' => $countryCode], ['id' => 'ASC']);

        return array_map($this->toDomain(...), $entities);
    }

    public function findCountrySyncs(): array
    {
        /** @var list<array{sourceId: string, countryCode: string, lastSyncedAt: ?string}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select('IDENTITY(s.source) AS sourceId', 's.countryCode AS countryCode', 'MAX(s.lastSyncedAt) AS lastSyncedAt')
            ->from(CountrySubscriptionEntity::class, 's')
            ->groupBy('s.source', 's.countryCode')
            ->orderBy('s.countryCode', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'sourceId' => Uuid::fromString($row['sourceId']),
            'countryCode' => $row['countryCode'],
            'lastSyncedAt' => $row['lastSyncedAt'] === null ? null : new DateTimeImmutable($row['lastSyncedAt']),
        ], $rows);
    }

    public function save(CountrySubscription $subscription): void
    {
        $entity = $this->findEntityOrCreate($subscription);
        $this->syncToEntity($subscription, $entity);
        $this->entityManager->persist($entity);
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $violation) {
            throw new ConflictException('Already subscribed to this country.', previous: $violation);
        }
    }

    public function remove(CountrySubscription $subscription): void
    {
        $entity = $this->entityManager->find(CountrySubscriptionEntity::class, $subscription->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function findEntityOrCreate(CountrySubscription $subscription): CountrySubscriptionEntity
    {
        $existing = $this->entityManager->find(CountrySubscriptionEntity::class, $subscription->getId());

        if ($existing !== null) {
            return $existing;
        }

        return new CountrySubscriptionEntity(
            id: $subscription->getId(),
            userId: $subscription->getUserId(),
            source: $this->entityManager->getReference(RadioSourceEntity::class, $subscription->getSourceId()),
            countryCode: $subscription->getCountryCode(),
            createdAt: $subscription->getCreatedAt(),
        );
    }

    private function syncToEntity(CountrySubscription $subscription, CountrySubscriptionEntity $entity): void
    {
        $entity->setPublicId($subscription->getPublicId());
        $entity->setLastSyncedAt($subscription->getLastSyncedAt());
    }

    private function toDomain(CountrySubscriptionEntity $entity): CountrySubscription
    {
        return CountrySubscription::reconstitute(new CountrySubscriptionState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            userId: $entity->getUserId(),
            sourceId: $entity->getSourceId(),
            countryCode: $entity->getCountryCode(),
            lastSyncedAt: $entity->getLastSyncedAt(),
            createdAt: $entity->getCreatedAt(),
        ));
    }
}

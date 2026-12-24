<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine\Repository;

use App\Session\Domain\Model\Device\Device;
use App\Session\Domain\Model\Device\DeviceState;
use App\Session\Domain\Repository\Device\DeviceRepositoryInterface;
use App\Session\Infrastructure\Doctrine\Entity\DeviceEntity;
use App\Session\Infrastructure\Doctrine\Entity\PlaybackDestinationEntity;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use Doctrine\ORM\EntityManagerInterface;

final class DeviceDoctrineRepository implements DeviceRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function findByUserId(Uuid $userId): array
    {
        $entities = $this->entityManager
            ->getRepository(DeviceEntity::class)
            ->findBy(['userId' => $userId], ['lastSeenAt' => 'DESC']);

        return array_map(fn (DeviceEntity $e) => $this->toDomain($e), $entities);
    }

    public function findByUserAndDevice(Uuid $userId, Uuid $deviceId): ?Device
    {
        $entity = $this->entityManager
            ->getRepository(DeviceEntity::class)
            ->findOneBy(['userId' => $userId, 'deviceId' => $deviceId]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByUserAndPublicId(Uuid $userId, PublicId $publicId): ?Device
    {
        $entity = $this->entityManager->getRepository(DeviceEntity::class)
            ->findOneBy(['userId' => $userId, 'publicId' => $publicId->toString()]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function save(Device $device): void
    {
        $entity = $this->findEntityOrCreate($device);
        $formerName = $entity->getName();
        if ($formerName === null || $formerName === $device->getName()) {
            $this->write($device, $entity);

            return;
        }
        $this->entityManager->wrapInTransaction(function () use ($device, $entity, $formerName): void {
            // PlaybackStore::register() reads the device's name under this account lock.
            $this->entityManager->getConnection()->executeQuery(
                'SELECT pg_advisory_xact_lock(hashtextextended(:owner,0))',
                ['owner' => $device->getUserId()->toString()],
            );
            $this->write($device, $entity);
            // A destination registered under a name of its own keeps it.
            $this->entityManager->createQuery(
                'UPDATE ' . PlaybackDestinationEntity::class . ' d SET d.name = :name'
                . ' WHERE d.userId = :owner AND d.deviceId = :device AND d.name = :formerName',
            )->execute([
                'name' => $device->getName(),
                'owner' => $device->getUserId()->toString(),
                'device' => $device->getDeviceId()->toString(),
                'formerName' => $formerName,
            ]);
        });
    }

    private function write(Device $device, DeviceEntity $entity): void
    {
        $this->syncToEntity($device, $entity);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();
    }

    public function remove(Device $device): void
    {
        $entity = $this->entityManager
            ->getRepository(DeviceEntity::class)
            ->find($device->getId());

        if ($entity !== null) {
            $this->entityManager->remove($entity);
            $this->entityManager->flush();
        }
    }

    private function findEntityOrCreate(Device $device): DeviceEntity
    {
        $existing = $this->entityManager
            ->getRepository(DeviceEntity::class)
            ->find($device->getId());

        if ($existing !== null) {
            return $existing;
        }

        return new DeviceEntity(
            userId: $device->getUserId(),
            deviceId: $device->getDeviceId(),
            id: $device->getId(),
            publicId: $device->getPublicId(),
        );
    }

    private function toDomain(DeviceEntity $entity): Device
    {
        return Device::reconstitute(new DeviceState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            userId: $entity->getUserId(),
            deviceId: $entity->getDeviceId(),
            name: $entity->getName(),
            lastSeenAt: $entity->getLastSeenAt(),
            createdAt: $entity->getCreatedAt(),
        ));
    }

    private function syncToEntity(Device $device, DeviceEntity $entity): void
    {
        $state = $device->getState();
        $entity->setName($state->name);
        $entity->setLastSeenAt($state->lastSeenAt);
    }
}

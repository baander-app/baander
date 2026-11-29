<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure;

use App\Session\Application\Port\DeviceOwnershipInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Application\Exception\EqOutputAssignmentConflict;
use App\UserPreference\Application\Exception\EqOutputAssignmentNotFound;
use App\UserPreference\Application\Port\EqOutputAssignmentPortInterface;
use App\UserPreference\Domain\Repository\EqDeviceProfileRepositoryInterface;
use App\UserPreference\Infrastructure\Doctrine\Entity\EqOutputAssignmentEntity;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/** @phpstan-import-type AssignmentData from EqOutputAssignmentPortInterface */
final readonly class EqOutputAssignmentAdapter implements EqOutputAssignmentPortInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DeviceOwnershipInterface $devices,
        private EqDeviceProfileRepositoryInterface $profiles,
    ) {}

    public function listAssignments(Uuid $userId): array
    {
        $rows = $this->entityManager->getRepository(EqOutputAssignmentEntity::class)->findBy(['userId' => $userId], ['createdAt' => 'ASC', 'publicId' => 'ASC']);
        return array_map(static fn(EqOutputAssignmentEntity $row): array => $row->toArray(), $rows);
    }

    public function getAssignment(Uuid $userId, PublicId $id): array
    {
        return $this->requireAssignment($userId, $id)->toArray();
    }

    public function createAssignment(Uuid $userId, PublicId $devicePublicId, string $outputKey, string $label, PublicId $profilePublicId): array
    {
        if (!$this->devices->ownsDevice($userId, $devicePublicId)) {
            throw new EqOutputAssignmentNotFound();
        }
        $this->requireProfile($userId, $profilePublicId);
        $row = new EqOutputAssignmentEntity($userId, $devicePublicId, $outputKey, $label, $profilePublicId);
        $this->entityManager->persist($row);
        $this->flush();
        return $row->toArray();
    }

    public function updateAssignment(Uuid $userId, PublicId $id, ?string $label, ?PublicId $profilePublicId, ?string $outputKey = null): array
    {
        $row = $this->requireAssignment($userId, $id);
        if ($profilePublicId !== null) {
            $this->requireProfile($userId, $profilePublicId);
        }
        $row->update($label, $profilePublicId, $outputKey);
        $this->flush();
        return $row->toArray();
    }

    public function deleteAssignment(Uuid $userId, PublicId $id): void
    {
        $this->entityManager->remove($this->requireAssignment($userId, $id));
        $this->entityManager->flush();
    }

    private function requireAssignment(Uuid $userId, PublicId $id): EqOutputAssignmentEntity
    {
        return $this->entityManager->getRepository(EqOutputAssignmentEntity::class)->findOneBy(['userId' => $userId, 'publicId' => $id->toString()]) ?? throw new EqOutputAssignmentNotFound();
    }

    private function requireProfile(Uuid $userId, PublicId $id): void
    {
        $profile = $this->profiles->findByPublicId($id);
        if ($profile === null || !$profile->getUserId()->equals($userId)) {
            throw new EqOutputAssignmentNotFound();
        }
    }

    private function flush(): void
    {
        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new EqOutputAssignmentConflict();
        } catch (ForeignKeyConstraintViolationException) {
            throw new EqOutputAssignmentNotFound();
        }
    }
}

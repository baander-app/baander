<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine\Repository;

use App\Auth\Domain\Model\SubsonicCredential;
use App\Auth\Domain\Repository\SubsonicCredentialRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\SubsonicCredentialEntity;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SubsonicCredentialRepository implements SubsonicCredentialRepositoryInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function findByUserId(Uuid $userId): ?SubsonicCredential
    {
        $entity = $this->entityManager
            ->getRepository(SubsonicCredentialEntity::class)
            ->findOneBy(['userId' => $userId]);

        return $entity?->toDomain();
    }

    public function save(SubsonicCredential $credential): void
    {
        $entity = $this->entityManager->find(SubsonicCredentialEntity::class, $credential->getId());
        if ($entity === null) {
            $entity = new SubsonicCredentialEntity(
                $credential->getId(),
                $credential->getUserId(),
                $credential->getPasswordCiphertext(),
                $credential->getCreatedAt(),
                $credential->getUpdatedAt(),
            );
            $this->entityManager->persist($entity);
        } else {
            $entity->setPasswordCiphertext($credential->getPasswordCiphertext());
            $entity->setUpdatedAt($credential->getUpdatedAt());
        }
        $this->entityManager->flush();
    }

    public function deleteByUserId(Uuid $userId): bool
    {
        $entity = $this->entityManager
            ->getRepository(SubsonicCredentialEntity::class)
            ->findOneBy(['userId' => $userId]);
        if ($entity === null) {
            return false;
        }
        $this->entityManager->remove($entity);
        $this->entityManager->flush();

        return true;
    }
}

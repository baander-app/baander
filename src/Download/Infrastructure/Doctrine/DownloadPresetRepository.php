<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Domain\Model\DownloadPreset;
use App\Download\Domain\Model\DownloadPresetState;
use App\Download\Domain\Model\PresetChoices;
use App\Download\Domain\Repository\DownloadPresetRepositoryInterface;
use App\Download\Infrastructure\Doctrine\Entity\DownloadPresetEntity;
use App\Shared\Domain\Model\PublicId;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DownloadPresetRepositoryInterface::class)]
final readonly class DownloadPresetRepository implements DownloadPresetRepositoryInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function add(DownloadPreset $preset): void
    {
        $row = new DownloadPresetEntity($preset->getState());
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    public function findByPublicId(PublicId $publicId): ?DownloadPreset
    {
        $row = $this->entityManager->createQuery('SELECT p FROM ' . DownloadPresetEntity::class . ' p WHERE p.publicId = :publicId')
            ->setParameter('publicId', $publicId->toString())
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : DownloadPreset::reconstitute(new DownloadPresetState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            userId: $row['userId'],
            devicePublicId: PublicId::fromString($row['devicePublicId']),
            name: $row['name'],
            choices: PresetChoices::fromArray($row['choices']),
            isDefault: $row['isDefault'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }
}

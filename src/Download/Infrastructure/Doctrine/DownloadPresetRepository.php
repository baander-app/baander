<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Application\Exception\DownloadPresetNameTaken;
use App\Download\Domain\Model\DownloadPreset;
use App\Download\Domain\Model\DownloadPresetState;
use App\Download\Domain\Model\PresetChoices;
use App\Download\Domain\Repository\DownloadPresetRepositoryInterface;
use App\Download\Infrastructure\Doctrine\Entity\DownloadPresetEntity;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads hydrate plain rows. A preset is inserted through the unit of work, flushed and detached;
 * every later write is one DQL statement on its ID. A write the database refuses for a taken name
 * answers DownloadPresetNameTaken, and one whose device is gone answers NotFoundException.
 */
#[AsAlias(DownloadPresetRepositoryInterface::class)]
final readonly class DownloadPresetRepository implements DownloadPresetRepositoryInterface
{
    private const string ENTITY = DownloadPresetEntity::class;

    /** Seeds the member's lock on a device's presets apart from the other advisory locks. */
    private const int DEVICE_LOCK_SEED = 20261217214000;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function add(DownloadPreset $preset): void
    {
        $row = new DownloadPresetEntity($preset->getState());
        $this->refusedWrite(function () use ($row): void {
            $this->entityManager->persist($row);
            $this->entityManager->flush();
        });
        $this->entityManager->detach($row);
    }

    public function findByPublicId(PublicId $publicId): ?DownloadPreset
    {
        $row = $this->entityManager->createQuery('SELECT p FROM ' . self::ENTITY . ' p WHERE p.publicId = :publicId')
            ->setParameter('publicId', $publicId->toString())
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function findOnDevice(Uuid $userId, PublicId $devicePublicId): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT p FROM ' . self::ENTITY . ' p WHERE p.userId = :user AND p.devicePublicId = :device ORDER BY p.createdAt ASC, p.id ASC',
        )
            ->setParameters(['user' => $userId->toString(), 'device' => $devicePublicId->toString()])
            ->getArrayResult();

        return array_map(self::hydrate(...), $rows);
    }

    public function findOneOnDevice(Uuid $userId, PublicId $devicePublicId, PublicId $publicId): ?DownloadPreset
    {
        $row = $this->entityManager->createQuery(
            'SELECT p FROM ' . self::ENTITY . ' p WHERE p.userId = :user AND p.devicePublicId = :device AND p.publicId = :publicId',
        )
            ->setParameters(['user' => $userId->toString(), 'device' => $devicePublicId->toString(), 'publicId' => $publicId->toString()])
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function save(DownloadPreset $preset): void
    {
        $state = $preset->getState();
        $this->refusedWrite(fn (): mixed => $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' p SET p.name = :name, p.choices = :choices, p.isDefault = :default, p.updatedAt = :updated WHERE p.id = :id',
        )
            ->setParameters([
                'name' => $state->name,
                'default' => $state->isDefault,
                'updated' => $state->updatedAt,
                'id' => $state->id->toString(),
            ])
            ->setParameter('choices', $state->choices->toArray(), Types::JSON)
            ->execute());
    }

    public function remove(DownloadPreset $preset): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . self::ENTITY . ' p WHERE p.id = :id')
            ->setParameter('id', $preset->getId()->toString())
            ->execute();
    }

    public function lockDevice(Uuid $userId, PublicId $devicePublicId): void
    {
        // SQL because DQL has no advisory lock. An advisory lock rather than the device's presets,
        // which may not exist yet, or its devices row, which a forget deletes before its presets.
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:device, ' . self::DEVICE_LOCK_SEED . '))',
            ['device' => $userId->toString() . ':' . $devicePublicId->toString()],
        );
    }

    /** @param callable(): mixed $write */
    private function refusedWrite(callable $write): void
    {
        try {
            $write();
        } catch (UniqueConstraintViolationException $taken) {
            throw new DownloadPresetNameTaken($taken);
        } catch (ForeignKeyConstraintViolationException $gone) {
            throw new NotFoundException('The device is not one of the member\'s registered devices.', previous: $gone);
        }
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): DownloadPreset
    {
        return DownloadPreset::reconstitute(new DownloadPresetState(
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

<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadEstimateState;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Infrastructure\Doctrine\Entity\DownloadEstimateEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DownloadEstimateRepositoryInterface::class)]
final readonly class DownloadEstimateRepository implements DownloadEstimateRepositoryInterface
{
    private const string ENTITY = DownloadEstimateEntity::class;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function add(DownloadEstimate $estimate): void
    {
        $row = new DownloadEstimateEntity($estimate->getState());
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    public function findByPublicId(PublicId $publicId): ?DownloadEstimate
    {
        $row = $this->entityManager->createQuery('SELECT e FROM ' . self::ENTITY . ' e WHERE e.publicId = :publicId')
            ->setParameter('publicId', $publicId->toString())
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function lockOwnedBy(Uuid $userId): array
    {
        $rows = $this->entityManager->createQuery('SELECT e FROM ' . self::ENTITY . ' e WHERE e.userId = :user ORDER BY e.id')
            ->setParameter('user', $userId->toString())
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();

        return array_map(self::hydrate(...), $rows);
    }

    public function save(DownloadEstimate $estimate): bool
    {
        $state = $estimate->getState();

        return $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' e SET e.state = :state, e.reason = :reason, e.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE e.id = :id AND e.generation = :generation',
        )->setParameters([
            'state' => $state->state->value,
            'reason' => $state->reason?->value,
            'id' => $state->id->toString(),
            'generation' => $state->generation,
        ])->execute() === 1;
    }

    /** @param array<string, mixed> $row a hydrated row keyed by field name */
    private static function hydrate(array $row): DownloadEstimate
    {
        $state = EstimateState::from($row['state']);

        return DownloadEstimate::reconstitute(new DownloadEstimateState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            userId: $row['userId'],
            cacheKey: $row['cacheKey'],
            state: $state,
            reason: $row['reason'] === null ? null : self::reason($state, $row['reason']),
            result: $row['result'] === null ? null : EstimateResult::fromArray($row['result']),
            generation: $row['generation'],
            leaseHolder: $row['leaseHolder'],
            leaseExpiresAt: $row['leaseExpiresAt'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }

    private static function reason(EstimateState $state, string $code): FailureReason|CancellationReason
    {
        return match ($state) {
            EstimateState::Failed => FailureReason::from($code),
            EstimateState::Cancelled => CancellationReason::from($code),
            default => throw new \UnexpectedValueException(sprintf('A %s estimate carries no reason, but holds "%s".', $state->value, $code)),
        };
    }
}

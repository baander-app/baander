<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EncoderPin;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\OfflineDownloadState;
use App\Download\Domain\Model\PauseReason;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\QueueReason;
use App\Download\Domain\Model\SourcePin;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Download\Infrastructure\Doctrine\Entity\OfflineDownloadEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads hydrate plain rows, so nothing managed goes stale behind a fenced statement or another
 * transaction. A download is inserted through the unit of work, flushed and detached; every later
 * write is one DQL update whose predicate is the fence, and the database clock stamps the lease
 * and updated_at in the statement.
 */
#[AsAlias(OfflineDownloadRepositoryInterface::class)]
final readonly class OfflineDownloadRepository implements OfflineDownloadRepositoryInterface
{
    private const string ENTITY = OfflineDownloadEntity::class;

    private const string HELD_UNDER_LEASE = 'd.id = :id AND d.generation = :generation AND d.leaseHolder = :holder AND d.state = :preparing';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function add(OfflineDownload $download): void
    {
        $row = new OfflineDownloadEntity($download->getState());
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    public function findByPublicId(PublicId $publicId): ?OfflineDownload
    {
        $row = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.publicId = :publicId')
            ->setParameter('publicId', $publicId->toString())
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function lockOwnedBy(Uuid $userId): array
    {
        $rows = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.userId = :user ORDER BY d.id')
            ->setParameter('user', $userId->toString())
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult();

        return array_map(self::hydrate(...), $rows);
    }

    public function save(OfflineDownload $download): bool
    {
        $state = $download->getState();

        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.state = :state, d.stage = :stage, d.reason = :reason, d.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE d.id = :id AND d.generation = :generation',
            [
                'state' => $state->state->value,
                'stage' => $state->stage?->value,
                'reason' => $state->reason?->value,
                'id' => $state->id->toString(),
                'generation' => $state->generation,
            ],
        );
    }

    public function claim(Uuid $downloadId, string $holder, int $leaseSeconds): ?DownloadLease
    {
        // The read of the new generation runs under the row lock the update took.
        return $this->entityManager->getConnection()->transactional(function () use ($downloadId, $holder, $leaseSeconds): ?DownloadLease {
            $claimed = $this->change(
                'UPDATE ' . self::ENTITY . ' d SET d.generation = d.generation + 1, d.leaseHolder = :holder,'
                . ' d.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ', d.state = :preparing, d.reason = NULL, d.updatedAt = CURRENT_TIMESTAMP()'
                . ' WHERE d.id = :id AND (d.state IN (:claimable) OR (d.state = :preparing AND d.leaseExpiresAt <= CURRENT_TIMESTAMP()))',
                [
                    'holder' => $holder,
                    'id' => $downloadId->toString(),
                    'preparing' => DownloadState::Preparing->value,
                    'claimable' => [DownloadState::Queued->value, DownloadState::Paused->value],
                ],
            );
            if (!$claimed) {
                return null;
            }
            $generation = $this->entityManager->createQuery('SELECT d.generation FROM ' . self::ENTITY . ' d WHERE d.id = :id')
                ->setParameter('id', $downloadId->toString())
                ->getSingleScalarResult();

            return new DownloadLease($downloadId, (int) $generation, $holder);
        });
    }

    public function renew(DownloadLease $lease, int $leaseSeconds): bool
    {
        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ' WHERE ' . self::HELD_UNDER_LEASE,
            self::leaseParameters($lease),
        );
    }

    public function recordProgress(DownloadLease $lease, PreparationStage $stage, int $percent): bool
    {
        if ($percent < 0 || $percent > 100) {
            throw new \InvalidArgumentException('Progress is a whole percentage from 0 to 100.');
        }

        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.stage = :stage, d.progressPercent = :percent, d.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
            ['stage' => $stage->value, 'percent' => $percent, ...self::leaseParameters($lease)],
        );
    }

    /** @param array<string, mixed> $parameters */
    private function change(string $dql, array $parameters): bool
    {
        return $this->entityManager->createQuery($dql)->setParameters($parameters)->execute() === 1;
    }

    /** @return array{id: string, generation: int, holder: string, preparing: string} */
    private static function leaseParameters(DownloadLease $lease): array
    {
        return ['id' => $lease->downloadId->toString(), 'generation' => $lease->generation, 'holder' => $lease->holder, 'preparing' => DownloadState::Preparing->value];
    }

    private static function expiresAfter(int $seconds): string
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A lease lasts at least a second.');
        }

        return "DATE_ADD(CURRENT_TIMESTAMP(), {$seconds}, 'second')";
    }

    /** @param array<string, mixed> $row a hydrated row keyed by field name */
    private static function hydrate(array $row): OfflineDownload
    {
        $state = DownloadState::from($row['state']);

        return OfflineDownload::reconstitute(new OfflineDownloadState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            userId: $row['userId'],
            devicePublicId: PublicId::fromString($row['devicePublicId']),
            videoId: $row['videoId'],
            state: $state,
            stage: $row['stage'] === null ? null : PreparationStage::from($row['stage']),
            reason: $row['reason'] === null ? null : self::reason($state, $row['reason']),
            progressPercent: $row['progressPercent'],
            selection: DownloadSelection::fromArray($row['selection']),
            encoderPin: $row['encoderPin'] === null ? null : EncoderPin::fromArray($row['encoderPin']),
            sourcePin: SourcePin::fromArray($row['sourcePin']),
            requestId: $row['requestId'],
            generation: $row['generation'],
            leaseHolder: $row['leaseHolder'],
            leaseExpiresAt: $row['leaseExpiresAt'],
            transferGeneration: $row['transferGeneration'],
            reservedBytes: (int) $row['reservedBytes'],
            fileBytes: $row['fileBytes'] === null ? null : (int) $row['fileBytes'],
            sha256: $row['sha256'],
            queuedAt: $row['queuedAt'],
            readyAt: $row['readyAt'],
            fetchedAt: $row['fetchedAt'],
            purgeAfter: $row['purgeAfter'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }

    /** One reason column holds the code of whichever state carries one. */
    private static function reason(DownloadState $state, string $code): QueueReason|PauseReason|FailureReason|CancellationReason
    {
        return match ($state) {
            DownloadState::Queued => QueueReason::from($code),
            DownloadState::Paused => PauseReason::from($code),
            DownloadState::Failed => FailureReason::from($code),
            DownloadState::Cancelled => CancellationReason::from($code),
            default => throw new \UnexpectedValueException(sprintf('A %s download carries no reason, but holds "%s".', $state->value, $code)),
        };
    }
}

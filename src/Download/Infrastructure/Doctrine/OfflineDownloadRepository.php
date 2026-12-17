<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\EncoderPin;
use App\Download\Domain\Model\EstimateResult;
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
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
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
        return $this->findOneBy('publicId', $publicId->toString());
    }

    public function findById(Uuid $id): ?OfflineDownload
    {
        return $this->findOneBy('id', $id->toString());
    }

    /** @param 'id'|'publicId' $field */
    private function findOneBy(string $field, string $value): ?OfflineDownload
    {
        $row = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.' . $field . ' = :value')
            ->setParameter('value', $value)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function claimable(int $limit): array
    {
        // SQL: DQL reads no JSON field. The predicates are those of the partial indexes on the
        // queue and on preparing leases, so each arm reads its index. No row lock: the media worker
        // reads outside a transaction, and claim()'s fenced update decides between two claimants.
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM offline_downloads"
            . " WHERE (state IN ('queued', 'paused') OR (state = 'preparing' AND lease_expires_at <= clock_timestamp()))"
            . " AND NOT (state = 'queued' AND reason IS NOT DISTINCT FROM :storage)"
            . " AND selection->>'original' = 'false'"
            . " ORDER BY CASE state WHEN 'preparing' THEN 0 WHEN 'paused' THEN 1 ELSE 2 END, queued_at, id"
            . ' LIMIT :limit',
            ['storage' => QueueReason::Storage->value, 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(Uuid::fromString(...), $ids);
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

    public function pinEncoder(DownloadLease $lease, EncoderPin $pin): bool
    {
        return $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' d SET d.encoderPin = :pin, d.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
        )
            ->setParameters(self::leaseParameters($lease))
            ->setParameter('pin', $pin->toArray(), Types::JSON)
            ->execute() === 1;
    }

    public function recordEstimate(DownloadLease $lease, EstimateResult $estimate, int $reservedBytes): bool
    {
        if ($reservedBytes < 0) {
            throw new \InvalidArgumentException('A reservation is not negative.');
        }

        return $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' d SET d.estimate = :estimate, d.reservedBytes = :reserved, d.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
        )
            ->setParameters(['reserved' => $reservedBytes, ...self::leaseParameters($lease)])
            ->setParameter('estimate', $estimate->toArray(), Types::JSON)
            ->execute() === 1;
    }

    public function release(DownloadLease $lease, QueueReason|PauseReason|FailureReason|CancellationReason $reason): bool
    {
        $state = match (true) {
            $reason instanceof QueueReason => DownloadState::Queued,
            $reason instanceof PauseReason => DownloadState::Paused,
            $reason instanceof FailureReason => DownloadState::Failed,
            $reason instanceof CancellationReason => DownloadState::Cancelled,
        };

        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.state = :state, d.reason = :reason, d.leaseHolder = NULL, d.leaseExpiresAt = NULL, d.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE ' . self::HELD_UNDER_LEASE,
            ['state' => $state->value, 'reason' => $reason->value, ...self::leaseParameters($lease)],
        );
    }

    public function complete(DownloadLease $lease, int $fileBytes, string $sha256): bool
    {
        if ($fileBytes < 1 || preg_match('/\A[0-9a-f]{64}\z/D', $sha256) !== 1) {
            throw new \InvalidArgumentException('A ready download has a file and its SHA-256 in lowercase hex.');
        }

        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.state = :ready, d.stage = NULL, d.reason = NULL, d.progressPercent = 100, d.fileBytes = :bytes, d.sha256 = :sha256,'
            . ' d.readyAt = CURRENT_TIMESTAMP(), d.leaseHolder = NULL, d.leaseExpiresAt = NULL, d.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
            ['ready' => DownloadState::Ready->value, 'bytes' => $fileBytes, 'sha256' => $sha256, ...self::leaseParameters($lease)],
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
            estimate: $row['estimate'] === null ? null : EstimateResult::fromArray($row['estimate']),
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

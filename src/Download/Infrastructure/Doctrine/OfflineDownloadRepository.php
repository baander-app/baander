<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadGroup;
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
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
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

    /** Seeds the member's request lock apart from the other member-keyed advisory locks. */
    private const int REQUEST_LOCK_SEED = 20261217200000;

    /** Seeds the one storage admission lock apart from the other advisory locks. */
    private const int ADMISSION_LOCK_SEED = 20261217200001;

    /** Seeds the one checksum claim lock apart from the other advisory locks. */
    private const int CHECKSUM_LOCK_SEED = 20261223170000;

    /** The conversions admitted to work: queued for a slot, preparing or paused. */
    private const string ADMITTED = "(state IN ('preparing', 'paused') OR (state = 'queued' AND reason = 'slot'))";

    /** The Originals prepared by their checksum; the state predicate is the preparing lease index's. */
    private const string HASHED = "state = 'preparing' AND stage = 'checksum' AND selection->>'original' = 'true'";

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

    public function findByRequestId(Uuid $userId, string $requestId): ?OfflineDownload
    {
        $row = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.userId = :user AND d.requestId = :request')
            ->setParameters(['user' => $userId->toString(), 'request' => $requestId])
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function findOwnedBy(Uuid $userId, ?PublicId $devicePublicId = null, ?DownloadGroup $group = null, ?int $limit = null, ?Uuid $after = null): array
    {
        $query = $this->ownedBy($userId, $devicePublicId, $group)->select('d')->orderBy('d.id', 'DESC')->setMaxResults($limit);
        if ($after !== null) {
            $query->andWhere('d.id < :after')->setParameter('after', $after->toString());
        }

        return array_map(self::hydrate(...), $query->getQuery()->getArrayResult());
    }

    public function countUndelivered(Uuid $userId, ?PublicId $devicePublicId = null): int
    {
        return (int) $this->ownedBy($userId, $devicePublicId, DownloadGroup::Undelivered)->select('COUNT(d.id)')->getQuery()->getSingleScalarResult();
    }

    /** @return list<string> */
    private static function keptStates(): array
    {
        $kept = array_filter(DownloadState::cases(), static fn (DownloadState $state): bool => $state->isActive() || $state->holdsFile());

        return array_column($kept, 'value');
    }

    private function ownedBy(Uuid $userId, ?PublicId $devicePublicId, ?DownloadGroup $group): QueryBuilder
    {
        $query = $this->entityManager->createQueryBuilder()->from(self::ENTITY, 'd')
            ->where('d.userId = :user')->setParameter('user', $userId->toString());
        if ($devicePublicId !== null) {
            $query->andWhere('d.devicePublicId = :device')->setParameter('device', $devicePublicId->toString());
        }

        return match ($group) {
            null => $query,
            DownloadGroup::Kept => $query->andWhere('d.state IN (:kept)')->setParameter('kept', self::keptStates()),
            DownloadGroup::Undelivered => $query
                ->andWhere('d.state = :failed OR (d.state = :cancelled AND d.reason <> :member) OR (d.state = :released AND d.fetchedAt IS NULL)')
                ->setParameter('failed', DownloadState::Failed->value)
                ->setParameter('cancelled', DownloadState::Cancelled->value)
                ->setParameter('member', CancellationReason::Member->value)
                ->setParameter('released', DownloadState::Released->value),
        };
    }

    public function findPageForAdmin(int $limit, ?Uuid $after = null): array
    {
        $query = $this->entityManager->createQuery(
            'SELECT d FROM ' . self::ENTITY . ' d' . ($after === null ? '' : ' WHERE d.id < :after') . ' ORDER BY d.id DESC',
        )->setMaxResults($limit);
        if ($after !== null) {
            $query->setParameter('after', $after->toString());
        }

        return array_map(self::hydrate(...), $query->getArrayResult());
    }

    public function countActive(Uuid $userId): int
    {
        return (int) $this->entityManager->createQuery('SELECT COUNT(d.id) FROM ' . self::ENTITY . ' d WHERE d.userId = :user AND d.state IN (:active)')
            ->setParameters([
                'user' => $userId->toString(),
                'active' => [DownloadState::Queued->value, DownloadState::Preparing->value, DownloadState::Paused->value],
            ])
            ->getSingleScalarResult();
    }

    public function queuePositions(Uuid $userId): array
    {
        // SQL: DQL has no window function and reads no JSON field. The inner predicate is the
        // queue index's, so the ranking reads every waiting download through it.
        $positions = $this->entityManager->getConnection()->fetchAllKeyValue(
            'SELECT id, position FROM ('
            . ' SELECT id, user_id, row_number() OVER ('
            . "   PARTITION BY reason IS NOT DISTINCT FROM 'storage'"
            . "   ORDER BY CASE state WHEN 'paused' THEN 0 ELSE 1 END, queued_at, id"
            . ' ) AS position'
            . " FROM offline_downloads WHERE state IN ('queued', 'paused') AND selection->>'original' = 'false'"
            . ' ) waiting WHERE user_id = :user',
            ['user' => $userId->toString()],
        );

        return array_map(intval(...), $positions);
    }

    public function lockRequests(Uuid $userId): void
    {
        // SQL because DQL has no advisory lock. An advisory lock rather than the member's download
        // rows, which do not exist before the first request.
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:user, ' . self::REQUEST_LOCK_SEED . '))',
            ['user' => $userId->toString()],
        );
    }

    public function lockAdmission(): void
    {
        // SQL because DQL has no advisory lock. Not a row lock: the storage in use sums every
        // download, and admission decides for a row that may not exist yet.
        $this->entityManager->getConnection()->executeQuery(
            "SELECT pg_advisory_xact_lock(hashtextextended('offline_downloads.storage', " . self::ADMISSION_LOCK_SEED . '))',
        );
    }

    public function storageInUse(): int
    {
        // SQL: DQL reads no JSON field.
        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COALESCE(SUM(CASE WHEN state IN ('ready', 'fetched') THEN COALESCE(file_bytes, 0) ELSE reserved_bytes END), 0)"
            . ' FROM offline_downloads'
            . " WHERE selection->>'original' = 'false' AND (state IN ('ready', 'fetched') OR " . self::ADMITTED . ')',
        );
    }

    public function storageReserved(): int
    {
        // SQL: DQL reads no JSON field.
        return (int) $this->entityManager->getConnection()->fetchOne(
            "SELECT COALESCE(SUM(reserved_bytes), 0) FROM offline_downloads WHERE selection->>'original' = 'false' AND " . self::ADMITTED
        );
    }

    public function reservationsWaitingAhead(OfflineDownload $download): array
    {
        $state = $download->getState();

        // SQL: DQL has no row comparison, which keeps the queue order's tie on the id.
        return array_map(intval(...), $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT reserved_bytes FROM offline_downloads WHERE state = 'queued' AND reason = :storage AND (queued_at, id) < (:queuedAt, :id)",
            ['storage' => QueueReason::Storage->value, 'queuedAt' => $state->queuedAt, 'id' => $state->id->toString()],
            ['queuedAt' => Types::DATETIME_IMMUTABLE],
        ));
    }

    public function waitingForStorage(int $limit): array
    {
        $ids = $this->entityManager->createQuery('SELECT d.publicId FROM ' . self::ENTITY . ' d WHERE d.state = :queued AND d.reason = :storage ORDER BY d.queuedAt, d.id')
            ->setParameters(['queued' => DownloadState::Queued->value, 'storage' => QueueReason::Storage->value])
            ->setMaxResults(max(1, $limit))
            ->getSingleColumnResult();

        return array_map(static fn (mixed $id): PublicId => PublicId::fromString((string) $id), array_values($ids));
    }

    public function lockWaitingForStorage(int $limit): array
    {
        // SQL because DQL has no SKIP LOCKED. A download a cancellation or an account departure
        // holds is about to end, and waiting for it would hold the admission lock.
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM offline_downloads WHERE state = 'queued' AND reason = :storage"
            . ' ORDER BY queued_at, id LIMIT :limit FOR UPDATE SKIP LOCKED',
            ['storage' => QueueReason::Storage->value, 'limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER],
        );
        if ($ids === []) {
            return [];
        }
        $rows = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.id IN (:ids) ORDER BY d.queuedAt, d.id')
            ->setParameter('ids', $ids)
            ->getArrayResult();

        return array_map(self::hydrate(...), $rows);
    }

    public function lockOwned(Uuid $userId, PublicId $publicId): ?OfflineDownload
    {
        $row = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.publicId = :download AND d.userId = :user')
            ->setParameters(['download' => $publicId->toString(), 'user' => $userId->toString()])
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function lockByPublicId(PublicId $publicId): ?OfflineDownload
    {
        $row = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.publicId = :publicId')
            ->setParameter('publicId', $publicId->toString())
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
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

        return $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' d SET d.state = :state, d.stage = :stage, d.reason = :reason, d.progressPercent = :progress,'
            . ' d.reservedBytes = :reserved, d.queuedAt = :queuedAt, d.fetchedAt = :fetchedAt, d.purgeAfter = :purgeAfter, d.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE d.id = :id AND d.generation = :generation',
        )
            ->setParameters([
                'state' => $state->state->value,
                'stage' => $state->stage?->value,
                'reason' => $state->reason?->value,
                'progress' => $state->progressPercent,
                'reserved' => $state->reservedBytes,
                'id' => $state->id->toString(),
                'generation' => $state->generation,
            ])
            ->setParameter('queuedAt', $state->queuedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('fetchedAt', $state->fetchedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('purgeAfter', $state->purgeAfter, Types::DATETIME_IMMUTABLE)
            ->execute() === 1;
    }

    public function claimChecksum(OfflineDownload $download, string $holder, int $leaseSeconds): ?DownloadLease
    {
        $connection = $this->entityManager->getConnection();
        $state = $download->getState();

        return $connection->transactional(function () use ($connection, $state, $holder, $leaseSeconds): ?DownloadLease {
            // SQL because DQL has no advisory lock. No row stands for "no checksum runs", so the
            // read and the claim are serialized by a lock of their own.
            $connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('offline_downloads.checksum', " . self::CHECKSUM_LOCK_SEED . '))');
            if ($this->checksumRuns()) {
                return null;
            }
            $claimed = $this->change(
                'UPDATE ' . self::ENTITY . ' d SET d.generation = d.generation + 1, d.leaseHolder = :holder,'
                . ' d.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ', d.updatedAt = CURRENT_TIMESTAMP()'
                . ' WHERE d.id = :id AND d.generation = :generation AND d.state = :preparing AND d.stage = :checksum',
                [
                    'holder' => $holder,
                    'id' => $state->id->toString(),
                    'generation' => $state->generation,
                    'preparing' => DownloadState::Preparing->value,
                    'checksum' => PreparationStage::Checksum->value,
                ],
            );

            return $claimed ? new DownloadLease($state->id, $state->generation + 1, $holder) : null;
        });
    }

    public function nextChecksum(): ?Uuid
    {
        if ($this->checksumRuns()) {
            return null;
        }
        // SQL: DQL reads no JSON field.
        $id = $this->entityManager->getConnection()->fetchOne('SELECT id FROM offline_downloads WHERE ' . self::HASHED . ' ORDER BY updated_at, id LIMIT 1');

        return $id === false ? null : Uuid::fromString((string) $id);
    }

    private function checksumRuns(): bool
    {
        // SQL: DQL reads no JSON field.
        return $this->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM offline_downloads WHERE ' . self::HASHED . ' AND lease_expires_at > clock_timestamp())',
        ) === true;
    }

    public function expireFetched(int $limit): int
    {
        // SQL because DQL has no SKIP LOCKED. A download a cancellation or an account departure
        // holds is about to end otherwise, and the next run expires what it skipped.
        return (int) $this->entityManager->getConnection()->executeStatement(
            "UPDATE offline_downloads SET state = 'expired', reason = NULL, updated_at = clock_timestamp() WHERE id IN ("
            . " SELECT id FROM offline_downloads WHERE state = 'fetched' AND purge_after <= clock_timestamp()"
            . ' ORDER BY purge_after LIMIT :limit FOR UPDATE SKIP LOCKED)',
            ['limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER],
        );
    }

    public function releaseUnfetched(int $days, int $limit): int
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('A prepared file waits at least a day for its fetch.');
        }

        // SQL because DQL has no SKIP LOCKED, as for expireFetched().
        return (int) $this->entityManager->getConnection()->executeStatement(
            "UPDATE offline_downloads SET state = 'released', reason = NULL, updated_at = clock_timestamp() WHERE id IN ("
            . " SELECT id FROM offline_downloads WHERE state = 'ready' AND (ready_at <= clock_timestamp() - make_interval(days => :days) OR video_id IS NULL)"
            . ' ORDER BY ready_at LIMIT :limit FOR UPDATE SKIP LOCKED)',
            ['days' => $days, 'limit' => max(1, $limit)],
            ['days' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
        );
    }

    public function lockHeldFilesAfter(?Uuid $afterId, int $limit): array
    {
        $sql = "SELECT id FROM offline_downloads WHERE state IN ('ready', 'fetched')";
        $parameters = ['limit' => max(1, $limit)];
        $types = ['limit' => ParameterType::INTEGER];
        if ($afterId !== null) {
            $sql .= ' AND id > CAST(:after AS uuid)';
            $parameters['after'] = $afterId->toString();
        }
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            $sql . ' ORDER BY id LIMIT :limit FOR UPDATE SKIP LOCKED',
            $parameters,
            $types,
        );
        if ($ids === []) {
            return [];
        }
        $rows = $this->entityManager->createQuery('SELECT d FROM ' . self::ENTITY . ' d WHERE d.id IN (:ids) ORDER BY d.id')
            ->setParameter('ids', $ids)
            ->getArrayResult();

        return array_map(self::hydrate(...), $rows);
    }

    public function lockEndedWithFiles(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }

        // SQL because DQL has no SKIP LOCKED: a failed download a retry holds goes on a later run.
        return $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT public_id FROM offline_downloads WHERE public_id IN (:ids)'
            . " AND state IN ('cancelled', 'failed', 'released', 'expired')"
            . ' AND (lease_expires_at IS NULL OR lease_expires_at <= clock_timestamp())'
            . ' ORDER BY public_id FOR UPDATE SKIP LOCKED',
            ['ids' => self::values($publicIds)],
            ['ids' => ArrayParameterType::STRING],
        ) |> self::publicIds(...);
    }

    public function existing(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $found = $this->entityManager->createQuery('SELECT d.publicId FROM ' . self::ENTITY . ' d WHERE d.publicId IN (:ids)')
            ->setParameter('ids', self::values($publicIds))
            ->getSingleColumnResult();

        return self::publicIds($found);
    }

    /**
     * @param list<mixed> $values
     * @return list<PublicId>
     */
    private static function publicIds(array $values): array
    {
        return array_map(static fn (mixed $value): PublicId => PublicId::fromString((string) $value), $values);
    }

    /**
     * @param list<PublicId> $publicIds
     * @return list<string>
     */
    private static function values(array $publicIds): array
    {
        return array_map(static fn (PublicId $id): string => $id->toString(), $publicIds);
    }

    public function claim(Uuid $downloadId, string $holder, int $leaseSeconds): ?DownloadLease
    {
        // The read of the new generation runs under the row lock the update took.
        return $this->entityManager->getConnection()->transactional(function () use ($downloadId, $holder, $leaseSeconds): ?DownloadLease {
            $claimed = $this->change(
                'UPDATE ' . self::ENTITY . ' d SET d.generation = d.generation + 1, d.leaseHolder = :holder,'
                . ' d.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ', d.lapsedLeases = CASE WHEN d.state = :preparing THEN d.lapsedLeases + 1 ELSE 0 END,'
                . ' d.state = :preparing, d.reason = NULL, d.updatedAt = CURRENT_TIMESTAMP()'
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

    public function failAbandoned(Uuid $downloadId, int $lapsedLeases): bool
    {
        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.state = :failed, d.reason = :reason, d.leaseHolder = NULL, d.leaseExpiresAt = NULL, d.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE d.id = :id AND d.state = :preparing AND d.leaseExpiresAt <= CURRENT_TIMESTAMP() AND d.lapsedLeases >= :counted',
            [
                'failed' => DownloadState::Failed->value,
                'reason' => FailureReason::EncodeFailed->value,
                'id' => $downloadId->toString(),
                'preparing' => DownloadState::Preparing->value,
                'counted' => $lapsedLeases - 1,
            ],
        );
    }

    public function renew(DownloadLease $lease, int $leaseSeconds): bool
    {
        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ' WHERE ' . self::HELD_UNDER_LEASE,
            self::leaseParameters($lease),
        );
    }

    public function recordProgress(DownloadLease $lease, PreparationStage $stage, int $percent, bool $advanced = false): bool
    {
        if ($percent < 0 || $percent > 100) {
            throw new \InvalidArgumentException('Progress is a whole percentage from 0 to 100.');
        }

        return $this->change(
            'UPDATE ' . self::ENTITY . ' d SET d.stage = :stage, d.progressPercent = :percent,' . ($advanced ? ' d.lapsedLeases = 0,' : '')
            . ' d.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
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

    public function releaseForStorage(DownloadLease $lease, EstimateResult $estimate, int $reservedBytes, QueueReason|FailureReason $reason): bool
    {
        if ($reason !== QueueReason::Storage && $reason !== FailureReason::ServerStorageFull) {
            throw new \InvalidArgumentException('A download set aside for its storage waits for storage or fails for it.');
        }

        return $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' d SET d.estimate = :estimate, d.reservedBytes = :reserved, d.state = :state, d.reason = :reason,'
            . ' d.leaseHolder = NULL, d.leaseExpiresAt = NULL, d.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
        )
            ->setParameters([
                'reserved' => $reservedBytes,
                'state' => ($reason instanceof QueueReason ? DownloadState::Queued : DownloadState::Failed)->value,
                'reason' => $reason->value,
                ...self::leaseParameters($lease),
            ])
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
            deviceCapabilities: $row['deviceCapabilities'],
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

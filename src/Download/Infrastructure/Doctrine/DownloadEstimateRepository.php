<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Doctrine;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\DownloadEstimateState;
use App\Download\Domain\Model\EstimateLease;
use App\Download\Domain\Model\EstimateRequest;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Infrastructure\Doctrine\Entity\DownloadEstimateEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads hydrate plain rows. An estimate is inserted through the unit of work, flushed and detached;
 * every later write is one statement whose predicate is the fence, and the database clock stamps
 * the lease and updated_at in the statement.
 */
#[AsAlias(DownloadEstimateRepositoryInterface::class)]
final readonly class DownloadEstimateRepository implements DownloadEstimateRepositoryInterface
{
    private const string ENTITY = DownloadEstimateEntity::class;

    /** Seeds the advisory lock key apart from the other member-keyed advisory locks. */
    private const int REQUEST_LOCK_SEED = 20261217190000;

    /** What a media worker may claim now; the state predicate is the partial queue index's. */
    private const string CLAIMABLE = "state IN ('queued', 'running') AND (state = 'queued' OR lease_expires_at <= clock_timestamp())";

    private const string HELD_UNDER_LEASE = 'e.id = :id AND e.generation = :generation AND e.leaseHolder = :holder AND e.state = :running';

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

    public function record(DownloadEstimate $measured): void
    {
        $state = $measured->getState();
        // SQL: DQL has no upsert. The conflict arm raises the generation, which fences a holder of
        // the member's estimate under the key. The row is selected from its parents, because a
        // member or video deleted during the measurement would violate a foreign key otherwise.
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO download_estimates (id, public_id, user_id, video_id, sample_key, cache_key, request, state, reason, result, progress_percent, generation, lease_holder, lease_expires_at, created_at, updated_at)'
            . ' SELECT CAST(:id AS uuid), :publicId, member.id, video.id, :sampleKey, :cacheKey, CAST(:request AS jsonb), :ready, NULL, CAST(:result AS jsonb), 100, 0, NULL, NULL, clock_timestamp(), clock_timestamp()'
            . ' FROM users member CROSS JOIN videos video WHERE member.id = :user AND video.id = :video FOR KEY SHARE'
            . ' ON CONFLICT ON CONSTRAINT uniq_download_estimates_user_id_cache_key DO UPDATE SET state = EXCLUDED.state, reason = NULL, result = EXCLUDED.result,'
            . ' progress_percent = 100, generation = download_estimates.generation + 1, lease_holder = NULL, lease_expires_at = NULL, updated_at = EXCLUDED.updated_at',
            [
                'id' => $state->id->toString(),
                'publicId' => $state->publicId->toString(),
                'user' => $state->userId->toString(),
                'video' => $state->videoId->toString(),
                'sampleKey' => $state->sampleKey,
                'cacheKey' => $state->cacheKey,
                'request' => $state->request->toArray(),
                'ready' => EstimateState::Ready->value,
                'result' => $state->result?->toArray(),
            ],
            ['request' => Types::JSON, 'result' => Types::JSON],
        );
    }

    public function findByPublicId(PublicId $publicId): ?DownloadEstimate
    {
        return $this->findOneBy('publicId', $publicId->toString());
    }

    public function findById(Uuid $id): ?DownloadEstimate
    {
        return $this->findOneBy('id', $id->toString());
    }

    /** @param 'id'|'publicId' $field */
    private function findOneBy(string $field, string $value): ?DownloadEstimate
    {
        $row = $this->entityManager->createQuery('SELECT e FROM ' . self::ENTITY . ' e WHERE e.' . $field . ' = :value')
            ->setParameter('value', $value)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : self::hydrate($row);
    }

    public function latestResult(string $sampleKey, ?string $cacheKey, DateTimeImmutable $since): ?EstimateResult
    {
        $query = $this->entityManager->createQuery(
            'SELECT e.result FROM ' . self::ENTITY . ' e WHERE e.sampleKey = :sampleKey AND e.state = :ready AND e.updatedAt > :since'
            . ($cacheKey === null ? '' : ' AND e.cacheKey = :cacheKey')
            . ' ORDER BY e.updatedAt DESC',
        )
            ->setParameters(['sampleKey' => $sampleKey, 'ready' => EstimateState::Ready->value])
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->setMaxResults(1);
        if ($cacheKey !== null) {
            $query->setParameter('cacheKey', $cacheKey);
        }
        $result = $query->getArrayResult()[0]['result'] ?? null;

        return is_array($result) ? EstimateResult::fromArray($result) : null;
    }

    public function settled(array $publicIds, int $quietSeconds): array
    {
        if ($publicIds === []) {
            return [];
        }
        if ($quietSeconds < 1) {
            throw new \InvalidArgumentException('An estimate is settled after at least a second.');
        }
        $found = $this->entityManager->createQuery(
            'SELECT e.publicId FROM ' . self::ENTITY . ' e WHERE e.publicId IN (:ids) AND e.state IN (:ended)'
            . " AND e.updatedAt <= DATE_SUB(CURRENT_TIMESTAMP(), {$quietSeconds}, 'second')",
        )
            ->setParameters([
                'ids' => self::values($publicIds),
                'ended' => [EstimateState::Ready->value, EstimateState::Failed->value, EstimateState::Cancelled->value],
            ])
            ->getSingleColumnResult();

        return self::publicIds($found);
    }

    public function existing(array $publicIds): array
    {
        if ($publicIds === []) {
            return [];
        }
        $found = $this->entityManager->createQuery('SELECT e.publicId FROM ' . self::ENTITY . ' e WHERE e.publicId IN (:ids)')
            ->setParameter('ids', self::values($publicIds))
            ->getSingleColumnResult();

        return self::publicIds($found);
    }

    public function deleteEnded(int $days, int $limit): int
    {
        if ($days < 1) {
            throw new \InvalidArgumentException('An ended estimate is kept for at least a day.');
        }

        // SQL because DQL has no SKIP LOCKED. A request holds the estimates it reads, and the next
        // run deletes what this one skipped.
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM download_estimates WHERE id IN ('
            . " SELECT id FROM download_estimates WHERE state IN ('ready', 'failed', 'cancelled') AND updated_at <= clock_timestamp() - make_interval(days => :days)"
            . ' ORDER BY updated_at LIMIT :limit FOR UPDATE SKIP LOCKED)',
            ['days' => $days, 'limit' => max(1, $limit)],
            ['days' => ParameterType::INTEGER, 'limit' => ParameterType::INTEGER],
        );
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

    public function claimable(int $limit): array
    {
        // SQL so the predicate is the partial index's. No row lock: the media worker reads outside
        // a transaction, and claim()'s fenced update decides between two claimants.
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM download_estimates WHERE ' . self::CLAIMABLE
            . ' ORDER BY created_at, id LIMIT :limit',
            ['limit' => max(1, $limit)],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(Uuid::fromString(...), $ids);
    }

    public function position(DownloadEstimate $estimate): ?int
    {
        $state = $estimate->getState();
        if ($state->state !== EstimateState::Queued) {
            return null;
        }
        $ahead = $this->entityManager->getConnection()->fetchOne(
            'SELECT count(*) FROM download_estimates WHERE ' . self::CLAIMABLE
            . ' AND (created_at, id) < (:createdAt, :id)',
            ['createdAt' => $state->createdAt, 'id' => $state->id->toString()],
            ['createdAt' => Types::DATETIME_IMMUTABLE],
        );

        return (int) $ahead + 1;
    }

    public function lockRequests(Uuid $userId): void
    {
        $this->entityManager->getConnection()->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:user, ' . self::REQUEST_LOCK_SEED . '))',
            ['user' => $userId->toString()],
        );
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
            'UPDATE ' . self::ENTITY . ' e SET e.state = :state, e.reason = :reason, e.result = :result, e.progressPercent = :progress, e.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE e.id = :id AND e.generation = :generation',
        )->setParameters([
            'state' => $state->state->value,
            'reason' => $state->reason?->value,
            'progress' => $state->progressPercent,
            'id' => $state->id->toString(),
            'generation' => $state->generation,
        ])->setParameter('result', $state->result?->toArray(), Types::JSON)->execute() === 1;
    }

    public function claim(Uuid $estimateId, string $holder, int $leaseSeconds): ?EstimateLease
    {
        // The read of the new generation runs under the row lock the update took.
        return $this->entityManager->getConnection()->transactional(function () use ($estimateId, $holder, $leaseSeconds): ?EstimateLease {
            $claimed = $this->change(
                'UPDATE ' . self::ENTITY . ' e SET e.generation = e.generation + 1, e.leaseHolder = :holder,'
                . ' e.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ', e.lapsedLeases = CASE WHEN e.state = :running THEN e.lapsedLeases + 1 ELSE 0 END,'
                . ' e.state = :running, e.reason = NULL, e.updatedAt = CURRENT_TIMESTAMP()'
                . ' WHERE e.id = :id AND (e.state = :queued OR (e.state = :running AND e.leaseExpiresAt <= CURRENT_TIMESTAMP()))',
                ['holder' => $holder, 'id' => $estimateId->toString(), 'running' => EstimateState::Running->value, 'queued' => EstimateState::Queued->value],
            );
            if (!$claimed) {
                return null;
            }
            $generation = $this->entityManager->createQuery('SELECT e.generation FROM ' . self::ENTITY . ' e WHERE e.id = :id')
                ->setParameter('id', $estimateId->toString())
                ->getSingleScalarResult();

            return new EstimateLease($estimateId, (int) $generation, $holder);
        });
    }

    public function failAbandoned(Uuid $estimateId, int $lapsedLeases): bool
    {
        return $this->change(
            'UPDATE ' . self::ENTITY . ' e SET e.state = :failed, e.reason = :reason, e.leaseHolder = NULL, e.leaseExpiresAt = NULL, e.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE e.id = :id AND e.state = :running AND e.leaseExpiresAt <= CURRENT_TIMESTAMP() AND e.lapsedLeases >= :counted',
            [
                'failed' => EstimateState::Failed->value,
                'reason' => FailureReason::EncodeFailed->value,
                'id' => $estimateId->toString(),
                'running' => EstimateState::Running->value,
                'counted' => $lapsedLeases - 1,
            ],
        );
    }

    public function renew(EstimateLease $lease, int $leaseSeconds): bool
    {
        return $this->change(
            'UPDATE ' . self::ENTITY . ' e SET e.leaseExpiresAt = ' . self::expiresAfter($leaseSeconds) . ' WHERE ' . self::HELD_UNDER_LEASE,
            self::leaseParameters($lease),
        );
    }

    public function recordProgress(EstimateLease $lease, int $percent): bool
    {
        if ($percent < 0 || $percent > 100) {
            throw new \InvalidArgumentException('Progress is a whole percentage from 0 to 100.');
        }

        return $this->change(
            'UPDATE ' . self::ENTITY . ' e SET e.progressPercent = :percent, e.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
            ['percent' => $percent, ...self::leaseParameters($lease)],
        );
    }

    public function complete(EstimateLease $lease, EstimateResult $result): bool
    {
        return $this->entityManager->createQuery(
            'UPDATE ' . self::ENTITY . ' e SET e.state = :ready, e.reason = NULL, e.result = :result, e.progressPercent = 100,'
            . ' e.leaseHolder = NULL, e.leaseExpiresAt = NULL, e.updatedAt = CURRENT_TIMESTAMP() WHERE ' . self::HELD_UNDER_LEASE,
        )
            ->setParameters(['ready' => EstimateState::Ready->value, ...self::leaseParameters($lease)])
            ->setParameter('result', $result->toArray(), Types::JSON)
            ->execute() === 1;
    }

    public function release(EstimateLease $lease, FailureReason|CancellationReason|null $reason): bool
    {
        $state = match (true) {
            $reason instanceof FailureReason => EstimateState::Failed,
            $reason instanceof CancellationReason => EstimateState::Cancelled,
            default => EstimateState::Queued,
        };

        return $this->change(
            'UPDATE ' . self::ENTITY . ' e SET e.state = :state, e.reason = :reason, e.leaseHolder = NULL, e.leaseExpiresAt = NULL, e.updatedAt = CURRENT_TIMESTAMP()'
            . ' WHERE ' . self::HELD_UNDER_LEASE,
            ['state' => $state->value, 'reason' => $reason?->value, ...self::leaseParameters($lease)],
        );
    }

    /** @param array<string, mixed> $parameters */
    private function change(string $dql, array $parameters): bool
    {
        return $this->entityManager->createQuery($dql)->setParameters($parameters)->execute() === 1;
    }

    /** @return array{id: string, generation: int, holder: string, running: string} */
    private static function leaseParameters(EstimateLease $lease): array
    {
        return ['id' => $lease->estimateId->toString(), 'generation' => $lease->generation, 'holder' => $lease->holder, 'running' => EstimateState::Running->value];
    }

    private static function expiresAfter(int $seconds): string
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A lease lasts at least a second.');
        }

        return "DATE_ADD(CURRENT_TIMESTAMP(), {$seconds}, 'second')";
    }

    /** @param array<string, mixed> $row a hydrated row keyed by field name */
    private static function hydrate(array $row): DownloadEstimate
    {
        $state = EstimateState::from($row['state']);

        return DownloadEstimate::reconstitute(new DownloadEstimateState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            userId: $row['userId'],
            videoId: $row['videoId'],
            sampleKey: $row['sampleKey'],
            cacheKey: $row['cacheKey'],
            request: EstimateRequest::fromArray($row['request']),
            state: $state,
            reason: $row['reason'] === null ? null : self::reason($state, $row['reason']),
            result: $row['result'] === null ? null : EstimateResult::fromArray($row['result']),
            progressPercent: $row['progressPercent'],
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

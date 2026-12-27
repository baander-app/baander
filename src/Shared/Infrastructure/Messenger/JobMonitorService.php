<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

use App\Shared\Application\PublicDiagnosticText;
use App\Shared\Domain\Model\Cursor;
use App\Shared\Domain\Model\JobStatus;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Entity\JobMonitorEntity;
use App\Shared\Infrastructure\Pagination\CursorPaginator;
use App\Shared\Infrastructure\Pagination\CursorResult;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use RuntimeException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * @phpstan-type JobMonitorSummary array{
 *     id: Uuid,
 *     jobId: string,
 *     name: string|null,
 *     queue: string|null,
 *     status: JobStatus,
 *     progress: int|null,
 *     attempt: int,
 *     retried: bool,
 *     startedAt: \DateTimeImmutable|null,
 *     finishedAt: \DateTimeImmutable|null,
 *     createdAt: \DateTimeImmutable,
 *     updatedAt: \DateTimeImmutable,
 *     exceptionClass: string|null,
 *     dataTruncated: bool,
 *     durationMicroseconds: int|null,
 * }
 */
final class JobMonitorService
{
    /**
     * The fields the job list and the running jobs show. The stored message and the error
     * detail are left out; only a single job's detail reads them.
     */
    private const string SUMMARY_FIELDS = 'j.id, j.jobId, j.name, j.queue, j.status, j.progress, j.attempt, j.retried, '
        . 'j.startedAt, j.finishedAt, j.createdAt, j.updatedAt, j.exceptionClass, j.dataTruncated, j.durationMicroseconds';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CursorPaginator $cursorPaginator,
        private readonly JsonEncoder $jsonEncoder,
    ) {
    }

    /**
     * Records the start of one delivery of a job and returns its attempt number.
     *
     * The first delivery creates the job's row. A later delivery of the same job ID (a
     * Messenger retry, a retry from the failure transport, or a redelivery after a worker
     * died) restarts that row: it runs again from the new start time, without the previous
     * attempt's finish time, progress or error. The row keeps its creation time and the
     * queue it was first received from. The upsert is atomic, so concurrent deliveries
     * still share one row. A job handled inline, outside any transport, has no queue.
     */
    public function startAttempt(string $jobId, string $name, ?string $queue, ?string $data, bool $dataTruncated): int
    {
        $now = $this->now();
        $attempt = $this->entityManager->getConnection()->fetchOne(
            <<<'SQL'
                INSERT INTO job_monitors (id, job_id, name, queue, status, queued_at, started_at, attempt, data, data_truncated, created_at, updated_at)
                VALUES (:id, :job_id, :name, :queue, :status, :now, :now, 1, :data, :data_truncated, :now, :now)
                ON CONFLICT (job_id) DO UPDATE SET
                    name = COALESCE(job_monitors.name, EXCLUDED.name),
                    queue = COALESCE(job_monitors.queue, EXCLUDED.queue),
                    status = EXCLUDED.status,
                    started_at = EXCLUDED.started_at,
                    finished_at = NULL,
                    attempt = job_monitors.attempt + 1,
                    progress = NULL,
                    exception = NULL,
                    exception_class = NULL,
                    data = EXCLUDED.data,
                    data_truncated = EXCLUDED.data_truncated,
                    updated_at = EXCLUDED.updated_at
                RETURNING attempt
            SQL,
            [
                'id' => (new Uuid())->toString(),
                'job_id' => $jobId,
                'name' => $name,
                'queue' => $queue,
                'status' => JobStatus::Running->value,
                'now' => $now,
                'data' => $data,
                'data_truncated' => $dataTruncated,
            ],
            [
                'queue' => $queue === null ? ParameterType::NULL : ParameterType::STRING,
                'data' => $data === null ? ParameterType::NULL : ParameterType::STRING,
                'data_truncated' => ParameterType::BOOLEAN,
            ],
        );

        if (!is_numeric($attempt)) {
            throw new RuntimeException(sprintf('Job monitor "%s" returned no attempt number.', $jobId));
        }

        return (int) $attempt;
    }

    /**
     * Finishes the given attempt; a stale attempt leaves a newer one untouched. Only a running
     * attempt completes, so a job cancelled at a checkpoint stays cancelled.
     *
     * @return bool whether the attempt was running and is now finished
     */
    public function markFinished(string $jobId, int $attempt): bool
    {
        return $this->completeAttempt($jobId, $attempt, JobStatus::Finished, null);
    }

    /** Fails the given attempt; a stale or no longer running attempt leaves the row untouched. */
    public function markFailed(string $jobId, int $attempt, \Throwable $exception): void
    {
        $this->completeAttempt($jobId, $attempt, JobStatus::Failed, $exception);
    }

    public function setProgress(string $jobId, int $progress): void
    {
        $this->updateJob($jobId, [
            'progress' => $progress,
            'updated_at' => $this->now(),
        ]);
    }

    public function setJobData(string $jobId, ?string $data, bool $dataTruncated = false): void
    {
        $this->updateJob($jobId, [
            'data' => $data,
            'data_truncated' => $dataTruncated,
            'updated_at' => $this->now(),
        ]);
    }

    /** @return list<JobMonitorEntity> */
    public function getRecent(int $limit = 50): array
    {
        return $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->findBy([], ['createdAt' => 'DESC'], $limit);
    }

    /** @return list<JobMonitorSummary> */
    public function getRunning(): array
    {
        /** @var list<JobMonitorSummary> */
        return $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->createQueryBuilder('j')
            ->select(self::SUMMARY_FIELDS)
            ->where('j.status = :status')
            ->setParameter('status', JobStatus::Running)
            ->orderBy('j.startedAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function setData(string $jobId, ?string $data, bool $dataTruncated): void
    {
        $this->updateJob($jobId, [
            'data' => $data,
            'data_truncated' => $dataTruncated,
            'updated_at' => $this->now(),
        ]);
    }

    /** @return array<string, int> */
    public function countByStatus(): array
    {
        $qb = $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->createQueryBuilder('j')
            ->select('j.status, COUNT(j.id) as count')
            ->groupBy('j.status');

        $results = $qb->getQuery()->getResult();

        $counts = [];
        foreach ($results as $row) {
            $counts[$row['status']->value] = (int) $row['count'];
        }

        return $counts;
    }

    public function findByJobIdOrFail(string $jobId): JobMonitorEntity
    {
        $monitor = $this->findByJobId($jobId);

        if ($monitor === null) {
            throw new RuntimeException(sprintf('Job monitor with jobId "%s" not found.', $jobId));
        }

        return $monitor;
    }

    /** A page of jobs; its items are JobMonitorSummary rows. */
    public function findWithCursor(
        JobMonitorFilter $filter,
        ?Cursor $cursor,
        int $limit,
        string $sort,
        string $direction,
    ): CursorResult {
        $qb = $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->createQueryBuilder('j')
            ->select(self::SUMMARY_FIELDS);

        // Apply filters
        if ($filter->status !== null) {
            $qb->andWhere('j.status = :status')
                ->setParameter('status', JobStatus::from($filter->status));
        }

        if ($filter->name !== null) {
            // The clients show the class name as words, so "scan library" finds ScanLibraryCommand.
            $qb->andWhere('LOWER(j.name) LIKE LOWER(:name)')
                ->setParameter('name', '%' . str_replace(' ', '', $filter->name) . '%');
        }

        if ($filter->queue !== null) {
            $qb->andWhere('j.queue = :queue')
                ->setParameter('queue', $filter->queue);
        }

        // Duration is the database-generated finished_at - started_at in microseconds.
        $sortColumn = match ($sort) {
            'createdAt' => 'j.createdAt',
            'startedAt' => 'j.startedAt',
            'finishedAt' => 'j.finishedAt',
            'duration' => 'j.durationMicroseconds',
            default => 'j.createdAt',
        };

        // Start, finish and duration are empty until a job starts or finishes; the paginator
        // sorts missing values lowest, so they lead ascending pages and close descending ones.
        return $this->cursorPaginator->paginate(
            $qb,
            $sortColumn,
            'j.jobId',
            $cursor,
            $limit,
            /** @param JobMonitorSummary $job */
            static function (array $job) use ($sort): array {
                return ['sort' => self::extractSortValue($job, $sort), 'id' => $job['jobId']];
            },
            withCount: false,
            descending: strtolower($direction) === 'desc',
            nullableSort: in_array($sort, ['startedAt', 'finishedAt', 'duration'], true),
        );
    }

    /**
     * Counts the jobs created in [$from, $to): the range includes its start and excludes its
     * end, so consecutive ranges count every job once. The analytics methods use the same range.
     *
     * @return array<string, int>
     */
    public function countByStatusAndDateRange(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $qb = $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->createQueryBuilder('j')
            ->select('j.status, COUNT(j.id) as count')
            ->where('j.createdAt >= :from AND j.createdAt < :to')
            ->setParameter('from', self::instant($from))
            ->setParameter('to', self::instant($to))
            ->groupBy('j.status');

        $results = $qb->getQuery()->getResult();

        $counts = [];
        foreach ($results as $row) {
            $counts[$row['status']->value] = (int) $row['count'];
        }

        return $counts;
    }

    /**
     * @return array{
     *     statusCounts: array<string, int>,
     *     jobTypeBreakdown: array<int, array{name: string, count: int}>,
     *     successRate: float,
     *     throughputPerHour: float,
     * }
     */
    public function getAnalyticsSummary(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        // Status counts
        $statusCounts = $this->countByStatusAndDateRange($from, $to);

        // Initialize all statuses to 0
        foreach (JobStatus::cases() as $status) {
            if (!isset($statusCounts[$status->value])) {
                $statusCounts[$status->value] = 0;
            }
        }

        // Job type breakdown
        $qb = $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->createQueryBuilder('j')
            ->select('j.name, COUNT(j.id) as count')
            ->where('j.createdAt >= :from AND j.createdAt < :to')
            ->setParameter('from', self::instant($from))
            ->setParameter('to', self::instant($to))
            ->groupBy('j.name')
            ->orderBy('count', 'DESC');

        $typeResults = $qb->getQuery()->getResult();

        $jobTypeBreakdown = [];
        foreach ($typeResults as $row) {
            $jobTypeBreakdown[] = [
                'name' => $row['name'] ?? '(unknown)',
                'count' => (int) $row['count'],
            ];
        }

        // Success rate: finished / (finished + failed + cancelled)
        $finished = $statusCounts[JobStatus::Finished->value];
        $failed = $statusCounts[JobStatus::Failed->value];
        $cancelled = $statusCounts[JobStatus::Cancelled->value];
        $completed = $finished + $failed + $cancelled;
        $successRate = $completed > 0 ? $finished / $completed : 0.0;

        // Throughput: completed jobs per hour
        $hours = max(($to->getTimestamp() - $from->getTimestamp()) / 3600, 0.001);
        $throughputPerHour = $completed / $hours;

        return [
            'statusCounts' => $statusCounts,
            'jobTypeBreakdown' => $jobTypeBreakdown,
            'successRate' => round($successRate, 4),
            'throughputPerHour' => round($throughputPerHour, 1),
        ];
    }

    /**
     * @return array{
     *     executionTimes: array<int, array{name: string, avg: float, median: float, p95: float}>,
     *     queueLatency: array<int, array{name: string, avg: float}>,
     * }
     */
    public function getAnalyticsTiming(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $conn = $this->entityManager->getConnection();

        // Execution times for successfully finished jobs (startedAt and finishedAt both non-null)
        $rows = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT j.name,
                       AVG(EXTRACT(EPOCH FROM (j.finished_at - j.started_at))) as avg_time,
                       PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (j.finished_at - j.started_at))) as median_time,
                       PERCENTILE_CONT(0.95) WITHIN GROUP (ORDER BY EXTRACT(EPOCH FROM (j.finished_at - j.started_at))) as p95_time
                FROM job_monitors j
                WHERE j.created_at >= CAST(:from AS TIMESTAMPTZ) AND j.created_at < CAST(:to AS TIMESTAMPTZ)
                  AND j.status = :finished_status
                  AND j.started_at IS NOT NULL
                  AND j.finished_at IS NOT NULL
                GROUP BY j.name
                ORDER BY avg_time DESC
            SQL,
            [
                'from' => self::instant($from),
                'to' => self::instant($to),
                'finished_status' => JobStatus::Finished->value,
            ],
        );

        $executionTimes = [];
        foreach ($rows as $row) {
            $executionTimes[] = [
                'name' => $row['name'] ?? '(unknown)',
                'avg' => round((float) $row['avg_time'], 2),
                'median' => round((float) $row['median_time'], 2),
                'p95' => round((float) $row['p95_time'], 2),
            ];
        }

        // Queue latency: startedAt - createdAt for finished jobs
        $latencyRows = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT j.name,
                       AVG(EXTRACT(EPOCH FROM (j.started_at - j.created_at))) as avg_latency
                FROM job_monitors j
                WHERE j.created_at >= CAST(:from AS TIMESTAMPTZ) AND j.created_at < CAST(:to AS TIMESTAMPTZ)
                  AND j.status = :finished_status
                  AND j.started_at IS NOT NULL
                GROUP BY j.name
                ORDER BY avg_latency DESC
            SQL,
            [
                'from' => self::instant($from),
                'to' => self::instant($to),
                'finished_status' => JobStatus::Finished->value,
            ],
        );

        $queueLatency = [];
        foreach ($latencyRows as $row) {
            $queueLatency[] = [
                'name' => $row['name'] ?? '(unknown)',
                'avg' => round((float) $row['avg_latency'], 2),
            ];
        }

        return [
            'executionTimes' => $executionTimes,
            'queueLatency' => $queueLatency,
        ];
    }

    /**
     * @return array{
     *     topFailingTypes: array<int, array{name: string, count: int}>,
     *     topExceptionClasses: array<int, array{class: string, count: int}>,
     *     retryFrequency: array{retried: int, total: int, rate: float},
     *     recentFailures: array<int, array{jobId: string, name: string|null, exceptionClass: string|null, exceptionMessage: string|null, failedAt: string|null}>,
     * }
     */
    public function getAnalyticsFailures(\DateTimeImmutable $from, \DateTimeImmutable $to, int $limit = 50): array
    {
        $conn = $this->entityManager->getConnection();

        // Top failing job types
        $failingTypes = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT j.name, COUNT(j.id) as count
                FROM job_monitors j
                WHERE j.created_at >= CAST(:from AS TIMESTAMPTZ) AND j.created_at < CAST(:to AS TIMESTAMPTZ)
                  AND j.status = :failed_status
                GROUP BY j.name
                ORDER BY count DESC
                LIMIT 10
            SQL,
            [
                'from' => self::instant($from),
                'to' => self::instant($to),
                'failed_status' => JobStatus::Failed->value,
            ],
        );

        $topFailingTypes = [];
        foreach ($failingTypes as $row) {
            $topFailingTypes[] = [
                'name' => $row['name'] ?? '(unknown)',
                'count' => (int) $row['count'],
            ];
        }

        // Top exception classes
        $exceptionClasses = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT j.exception_class, COUNT(j.id) as count
                FROM job_monitors j
                WHERE j.created_at >= CAST(:from AS TIMESTAMPTZ) AND j.created_at < CAST(:to AS TIMESTAMPTZ)
                  AND j.status = :failed_status
                  AND j.exception_class IS NOT NULL
                GROUP BY j.exception_class
                ORDER BY count DESC
                LIMIT 10
            SQL,
            [
                'from' => self::instant($from),
                'to' => self::instant($to),
                'failed_status' => JobStatus::Failed->value,
            ],
        );

        $topExceptionClasses = [];
        foreach ($exceptionClasses as $row) {
            $topExceptionClasses[] = [
                'class' => $row['exception_class'],
                'count' => (int) $row['count'],
            ];
        }

        // Retry frequency (within date range)
        $retryStats = $conn->fetchAssociative(
            <<<'SQL'
                SELECT COUNT(*) FILTER (WHERE j.retried = true) as retried,
                       COUNT(*) as total
                FROM job_monitors j
                WHERE j.created_at >= CAST(:from AS TIMESTAMPTZ) AND j.created_at < CAST(:to AS TIMESTAMPTZ)
                  AND j.status = :failed_status
            SQL,
            [
                'from' => self::instant($from),
                'to' => self::instant($to),
                'failed_status' => JobStatus::Failed->value,
            ],
        );

        $retried = (int) ($retryStats['retried'] ?? 0);
        $total = (int) ($retryStats['total'] ?? 0);
        $retryRate = $total > 0 ? $retried / $total : 0.0;

        // Recent failures
        $recentFailures = $conn->fetchAllAssociative(
            <<<'SQL'
                SELECT j.job_id, j.name, j.exception_class,
                       j.exception->>'message' as exception_message,
                       j.finished_at
                FROM job_monitors j
                WHERE j.created_at >= CAST(:from AS TIMESTAMPTZ) AND j.created_at < CAST(:to AS TIMESTAMPTZ)
                  AND j.status = :failed_status
                ORDER BY j.finished_at DESC
                LIMIT :limit
            SQL,
            [
                'from' => self::instant($from),
                'to' => self::instant($to),
                'failed_status' => JobStatus::Failed->value,
                'limit' => $limit,
            ],
        );

        $recentFailureList = [];
        foreach ($recentFailures as $row) {
            $recentFailureList[] = [
                'jobId' => $row['job_id'],
                'name' => $row['name'],
                'exceptionClass' => $row['exception_class'],
                'exceptionMessage' => is_string($row['exception_message']) ? PublicDiagnosticText::redact($row['exception_message']) : null,
                // PostgreSQL's text form is not RFC 3339; give the same form as the job endpoints.
                'failedAt' => is_string($row['finished_at']) ? (new \DateTimeImmutable($row['finished_at']))->format(\DateTimeInterface::ATOM) : null,
            ];
        }

        return [
            'topFailingTypes' => $topFailingTypes,
            'topExceptionClasses' => $topExceptionClasses,
            'retryFrequency' => [
                'retried' => $retried,
                'total' => $total,
                'rate' => round($retryRate, 4),
            ],
            'recentFailures' => $recentFailureList,
        ];
    }

    /**
     * Ends the job's running attempt as cancelled, after its handler stopped at a cancellation
     * checkpoint. A job that is not running is left as it is.
     */
    public function markCancelled(string $jobId): void
    {
        $now = $this->now();
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE job_monitors SET status = :status, finished_at = GREATEST(CAST(:now AS TIMESTAMPTZ), started_at), updated_at = :now WHERE job_id = :job_id AND status = :running',
            ['status' => JobStatus::Cancelled->value, 'now' => $now, 'job_id' => $jobId, 'running' => JobStatus::Running->value],
        );
    }

    /**
     * Records a finished job as cancelled, once the work it queued was cancelled. The time it
     * finished stays; a job that is no longer finished keeps its status.
     */
    public function cancelFinished(string $jobId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE job_monitors SET status = :status, updated_at = :now WHERE job_id = :job_id AND status = :finished',
            ['status' => JobStatus::Cancelled->value, 'now' => $this->now(), 'job_id' => $jobId, 'finished' => JobStatus::Finished->value],
        );
    }

    /**
     * Claims a failed job for its one retry. The conditional update lets only one of two
     * concurrent retries through, so the job's message is dispatched again at most once.
     *
     * @return bool false when the job is not failed or was already retried
     */
    public function claimRetry(string $jobId): bool
    {
        return $this->entityManager->getConnection()->executeStatement(
            'UPDATE job_monitors SET retried = true, updated_at = :now WHERE job_id = :job_id AND status = :status AND retried = false',
            ['now' => $this->now(), 'job_id' => $jobId, 'status' => JobStatus::Failed->value],
        ) === 1;
    }

    /** Gives back a retry claim whose dispatch failed, so the job can be retried again. */
    public function releaseRetry(string $jobId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE job_monitors SET retried = false, updated_at = :now WHERE job_id = :job_id',
            ['now' => $this->now(), 'job_id' => $jobId],
        );
    }

    public function markRetriedWithAudit(string $jobId, string $newJobId, string $userId): void
    {
        $monitor = $this->findByJobIdOrFail($jobId);
        $monitor->markRetried();

        // appendAuditLog calls flush() internally, so no additional flush needed
        $this->appendAuditLog($jobId, [
            'action' => 'retry',
            'newJobId' => $newJobId,
            'userId' => $userId,
            'at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ]);
    }

    /** @param array<string, mixed> $entry */
    public function appendAuditLog(string $jobId, array $entry): void
    {
        $monitor = $this->findByJobIdOrFail($jobId);

        $currentLog = $monitor->getAuditLog();
        $entries = $currentLog !== null ? $this->jsonEncoder->decode($currentLog, 'json') : [];
        $entries[] = $entry;

        $monitor->setAuditLog($this->jsonEncoder->encode($entries, 'json'));
        $this->entityManager->flush();
    }

    /**
     * Prune completed (finished, failed, cancelled) job monitors older than the given date.
     *
     * @return int Number of pruned rows
     */
    public function prune(\DateTimeImmutable $olderThan): int
    {
        return (int) $this->prunable($this->entityManager->createQueryBuilder()->delete(JobMonitorEntity::class, 'j'), $olderThan)
            ->getQuery()
            ->execute();
    }

    /** Counts the job monitors prune() would delete. */
    public function countPrunable(\DateTimeImmutable $olderThan): int
    {
        return (int) $this->prunable($this->entityManager->createQueryBuilder()->select('COUNT(j.id)')->from(JobMonitorEntity::class, 'j'), $olderThan)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function prunable(QueryBuilder $qb, \DateTimeImmutable $olderThan): QueryBuilder
    {
        return $qb
            ->where('j.status IN (:statuses)')
            ->andWhere('j.createdAt < :olderThan')
            ->setParameter('statuses', [JobStatus::Finished, JobStatus::Failed, JobStatus::Cancelled])
            ->setParameter('olderThan', self::instant($olderThan));
    }

    /** The job's status, or null when there is no such job. */
    public function findStatus(string $jobId): ?JobStatus
    {
        $status = $this->entityManager->getConnection()->fetchOne(
            'SELECT status FROM job_monitors WHERE job_id = :job_id',
            ['job_id' => $jobId],
        );

        return is_string($status) ? JobStatus::from($status) : null;
    }

    public function findByJobId(string $jobId): ?JobMonitorEntity
    {
        return $this->entityManager
            ->getRepository(JobMonitorEntity::class)
            ->findOneBy(['jobId' => $jobId]);
    }

    /**
     * Records the outcome of one attempt and returns whether the attempt was still running.
     * The finish time is never before the attempt's start, even when the clock went back in
     * between; chk_job_monitors_finished_at enforces that.
     */
    private function completeAttempt(string $jobId, int $attempt, JobStatus $status, ?\Throwable $exception): bool
    {
        $now = $this->now();

        return $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE job_monitors
                SET status = :status,
                    finished_at = GREATEST(CAST(:now AS TIMESTAMPTZ), started_at),
                    exception_class = :exception_class,
                    exception = CAST(:exception AS JSONB),
                    updated_at = :now
                WHERE job_id = :job_id AND attempt = :attempt AND status = :running
            SQL,
            [
                'status' => $status->value,
                'running' => JobStatus::Running->value,
                'now' => $now,
                'exception_class' => $exception === null ? null : $exception::class,
                'exception' => $exception === null ? null : json_encode([
                    'message' => $exception->getMessage(),
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ], JSON_THROW_ON_ERROR),
                'job_id' => $jobId,
                'attempt' => $attempt,
            ],
            [
                'exception_class' => $exception === null ? ParameterType::NULL : ParameterType::STRING,
                'exception' => $exception === null ? ParameterType::NULL : ParameterType::STRING,
                'attempt' => ParameterType::INTEGER,
            ],
        ) === 1;
    }

    /**
     * Perform a lightweight DBAL UPDATE for a single job monitor row.
     *
     * Avoids loading the entity and flushing the UnitOfWork, which removes
     * flush churn and lost-update races when many status updates arrive.
     *
     * @param array<string, mixed> $data
     */
    private function updateJob(string $jobId, array $data): void
    {
        $types = ['job_id' => ParameterType::STRING];
        foreach ($data as $column => $value) {
            $types[$column] = match (true) {
                is_bool($value) => ParameterType::BOOLEAN,
                is_int($value) => ParameterType::INTEGER,
                $value === null => ParameterType::NULL,
                default => ParameterType::STRING,
            };
        }
        $this->entityManager->getConnection()->update('job_monitors', $data, ['job_id' => $jobId], $types);
    }

    private function now(): string
    {
        return self::instant(new \DateTimeImmutable());
    }

    /**
     * An instant as a timestamptz literal. The offset makes it independent of the PHP and
     * session time zones, and the microseconds survive the columns' full precision.
     */
    private static function instant(\DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s.uP');
    }

    /**
     * Extract the sort value from a job for cursor-based pagination. Instants keep their
     * microseconds: a cursor cut to whole seconds would sort before its own row.
     *
     * @param JobMonitorSummary $job
     */
    private static function extractSortValue(array $job, string $sort): ?string
    {
        if ($sort === 'duration') {
            return $job['durationMicroseconds'] === null ? null : (string) $job['durationMicroseconds'];
        }

        $instant = match ($sort) {
            'startedAt' => $job['startedAt'],
            'finishedAt' => $job['finishedAt'],
            default => $job['createdAt'],
        };

        return $instant === null ? null : self::instant($instant);
    }
}

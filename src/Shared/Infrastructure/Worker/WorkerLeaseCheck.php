<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use App\Shared\Infrastructure\Doctrine\Platform\UnansweredQuery;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A worker process's own check that its boot still holds the deployment lease, on a dedicated
 * connection. It never acquires, renews or releases the lease.
 *
 * A denial ends the process's authority at once. No answer, as when PostgreSQL or the pooler is
 * slow, is not a denial: authority then lasts as long as the last confirmed lease does.
 *
 * Invariant, as in LeaseAuthority: it ends before the lease can. The confirmed remainder counts
 * from before the query was sent, by the host's monotonic clock, less the safety margin, and only
 * another confirmation moves the end.
 */
#[Exclude]
final class WorkerLeaseCheck
{
    /** How long the first check is repeated, before which nothing was confirmed. */
    public const float START_SECONDS = 10.0;
    private const float RETRY_GAP_SECONDS = 0.25;

    private ?float $confirmedUntil = null;

    /**
     * @param string $denial the message for a boot without the lease
     * @param (Closure(): float)|null $clock the host's monotonic clock
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly DeploymentLease $lease,
        private readonly string $denial,
        private readonly int $statementTimeoutMs = 1000,
        private readonly int $lockTimeoutMs = 250,
        private readonly float $startSeconds = self::START_SECONDS,
        private readonly ?Closure $clock = null,
    ) {
        if ($lockTimeoutMs < 1 || $statementTimeoutMs < $lockTimeoutMs || $statementTimeoutMs > 60000) {
            throw new \InvalidArgumentException('A lease check requires positive lock/statement timeouts bounded to 60 seconds.');
        }
    }

    /**
     * Statement/lock timeouts do not bound connection setup, network I/O or commit.
     *
     * @throws \RuntimeException|DriverException the first for a denial, the second once nothing confirms the lease any more
     */
    public function assertActive(): void
    {
        if (!$this->connection->isAutoCommit() || $this->connection->getTransactionNestingLevel() !== 0) {
            throw new \LogicException('A lease check requires a dedicated idle autocommit connection.');
        }
        $repeatedUntil = $this->confirmedUntil ?? $this->now() + $this->startSeconds;
        while (true) {
            $asked = $this->now();
            try {
                $observed = $this->observe();
                break;
            } catch (\Throwable $error) {
                if (!UnansweredQuery::caused($error) || $this->now() >= $repeatedUntil) {
                    throw $error;
                }
                if ($this->confirmedUntil !== null) {
                    return;
                }
                usleep((int) (self::RETRY_GAP_SECONDS * 1e6));
            }
        }
        if ($observed?->lease->epoch !== $this->lease->epoch) {
            $this->confirmedUntil = null;
            $this->close();
            throw new \RuntimeException($this->denial);
        }
        // A lease is never granted for longer, whatever a database clock that was set says.
        $this->confirmedUntil = $asked + min(LeaseAuthority::CONTROL_TTL_SECONDS, $observed->remainingSeconds) - LeaseAuthority::SAFETY_MARGIN_SECONDS;
    }

    /** A plain read of committed state, which delays no replacement of the lease. */
    private function observe(): ?ObservedDeploymentLease
    {
        try {
            $this->connection->beginTransaction();
            $this->connection->executeQuery("SELECT set_config('statement_timeout', :statement, true), set_config('lock_timeout', :lock, true)", ['statement' => $this->statementTimeoutMs . 'ms', 'lock' => $this->lockTimeoutMs . 'ms'])->free();
            $observed = ObservedDeploymentLease::read($this->connection, $this->lease->namespace, $this->lease->bootId);
            $this->connection->commit();

            return $observed;
        } catch (\Throwable $error) {
            // After a failed BEGIN or COMMIT the nesting level says nothing about the session.
            $this->close();
            throw $error;
        }
    }

    private function close(): void
    {
        try {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        } catch (\Throwable) {
            // The check's own outcome is the one to report.
        }
        try {
            $this->connection->close();
        } catch (\Throwable) {
            // As above.
        }
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }
}

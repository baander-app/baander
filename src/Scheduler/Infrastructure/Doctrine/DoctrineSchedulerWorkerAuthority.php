<?php

declare(strict_types=1);

namespace App\Scheduler\Infrastructure\Doctrine;

use App\Scheduler\Application\Port\SchedulerWorkerAuthorityInterface;
use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerLeaseCheck;
use App\Shared\Infrastructure\Worker\WorkerRoles;
use Baander\Core\EnvironmentVariable;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Scheduler preflight on a dedicated connection; never acquires, renews or releases a lease. */
#[Exclude]
final class DoctrineSchedulerWorkerAuthority implements SchedulerWorkerAuthorityInterface
{
    private const string DENIAL = 'Scheduler worker requires active deployment authority.';

    private readonly ?WorkerLeaseCheck $check;

    public function __construct(
        Connection $connection,
        ?DeploymentLease $authority = null,
        int $statementTimeoutMs = 1000,
        int $lockTimeoutMs = 250,
        float $startSeconds = WorkerLeaseCheck::START_SECONDS,
    ) {
        $this->check = $authority === null ? null : new WorkerLeaseCheck($connection, $authority, self::DENIAL, $statementTimeoutMs, $lockTimeoutMs, $startSeconds);
    }

    public static function fromDsn(string $databaseUrl): self
    {
        if ($databaseUrl === '' || str_contains($databaseUrl, "\0")) {
            throw new \InvalidArgumentException('Scheduler authority requires an explicit database URL.');
        }
        $authority = null;
        // The scheduler's own process, or a process that hosts the scheduler loop among others.
        if (WorkerRoles::includes(WorkerRoles::SCHEDULER)) {
            $namespace = getenv(EnvironmentVariable::BAANDER_WORKER_NAMESPACE);
            $bootId = getenv(EnvironmentVariable::BAANDER_WORKER_BOOT_ID);
            $epoch = getenv(EnvironmentVariable::BAANDER_WORKER_LEASE_EPOCH);
            if ($namespace !== false && $bootId !== false && $epoch !== false) {
                $epochValue = filter_var($epoch, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                try {
                    if (preg_match('/\A[1-9][0-9]*\z/D', $epoch) !== 1 || $epochValue === false) {
                        throw new \InvalidArgumentException();
                    }
                    $authority = new DeploymentLease($namespace, $bootId, $epochValue);
                } catch (\InvalidArgumentException) {
                    throw new \RuntimeException('Scheduler worker authority context is invalid.');
                }
            }
        }
        return new self(DedicatedConnectionFactory::fromUrl($databaseUrl), $authority);
    }

    public function assertActive(): void
    {
        ($this->check ?? throw new \RuntimeException(self::DENIAL))->assertActive();
    }
}

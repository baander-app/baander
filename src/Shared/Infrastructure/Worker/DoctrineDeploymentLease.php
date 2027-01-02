<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * DBAL-owned migration table, using a dedicated idle autocommit connection.
 * Expiry revokes renewal, never authorizes takeover. This primitive neither
 * verifies Docker containment nor fences business writes or external effects.
 * SQL statement/lock timeouts do not bound connection setup, network I/O or commit.
 */
#[Exclude]
final class DoctrineDeploymentLease
{
    private readonly DeploymentJournalTransaction $transaction;

    public function __construct(private readonly Connection $connection, DeploymentJournalLimits $limits = new DeploymentJournalLimits())
    {
        $this->transaction = new DeploymentJournalTransaction($connection, $limits);
    }

    /**
     * A null result includes duplicate same-boot claims; uncertain outcomes require reconciliation, not blind retries.
     * @phpstan-impure
     */
    public function acquire(string $namespace, string $bootId, int $ttlSeconds): ?DeploymentLease
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        $this->validateTtl($ttlSeconds);
        $row = $this->transaction->run(function () use ($namespace, $bootId, $ttlSeconds): array|false {
            DeploymentNamespaceLock::acquire($this->connection, $namespace);
            if ($this->connection->fetchOne(<<<'SQL'
                SELECT 1 FROM worker_deployment_boots b
                WHERE b.namespace = :namespace AND b.boot_id = :boot AND b.retirement_requested_at IS NULL
                    AND b.retired_at IS NULL AND b.manifest_hash IS NOT NULL
                    AND (SELECT count(*) FROM worker_deployment_containers i WHERE i.namespace = b.namespace AND i.boot_id = b.boot_id) = 2
                    AND EXISTS (SELECT 1 FROM worker_deployment_containers i WHERE i.namespace = b.namespace AND i.boot_id = b.boot_id AND i.unit = 'control' AND i.start_claimed_at IS NOT NULL)
                SQL, ['namespace' => $namespace, 'boot' => $bootId]) === false) {
                return false;
            }
            return $this->connection->fetchAssociative(<<<'SQL'
            INSERT INTO worker_deployment_leases (namespace, owner_boot_id, epoch, state, expires_at)
            VALUES (:namespace, :boot, 1, 'active', clock_timestamp() + make_interval(secs => :ttl))
            ON CONFLICT (namespace) DO UPDATE SET owner_boot_id = EXCLUDED.owner_boot_id,
                epoch = worker_deployment_leases.epoch + 1, state = 'active', expires_at = clock_timestamp() + make_interval(secs => :ttl)
            WHERE worker_deployment_leases.state = 'available'
            RETURNING epoch
            SQL, ['namespace' => $namespace, 'boot' => $bootId, 'ttl' => $ttlSeconds]);
        });

        return $row === false ? null : new DeploymentLease($namespace, $bootId, (int) $row['epoch']);
    }

    /** Trusted-controller reconciliation only; observing a token never grants admission or containment. */
    public function findForContainment(string $namespace): ?DeploymentLease
    {
        DeploymentLease::validateIdentity($namespace, str_repeat('0', 32));
        $row = $this->transaction->run(fn (): array|false => $this->connection->fetchAssociative(
            "SELECT owner_boot_id, epoch FROM worker_deployment_leases WHERE namespace = :namespace AND state = 'active'",
            ['namespace' => $namespace],
        ));
        return $row === false ? null : new DeploymentLease($namespace, $row['owner_boot_id'], (int) $row['epoch']);
    }

    /**
     * The boot's active lease, when it stays valid for more than $ttlSeconds and the boot is not
     * retiring. Reads without locking or renewing; observing grants no admission of its own.
     */
    public function observe(string $namespace, string $bootId, int $ttlSeconds): ?DeploymentLease
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        $this->validateTtl($ttlSeconds);
        $epoch = $this->transaction->run(fn (): mixed => $this->connection->fetchOne(<<<'SQL'
            SELECT epoch FROM worker_deployment_leases l
            WHERE namespace = :namespace AND owner_boot_id = :boot AND state = 'active'
                AND expires_at > clock_timestamp() + make_interval(secs => :ttl)
                AND EXISTS (SELECT 1 FROM worker_deployment_boots b WHERE b.namespace = l.namespace AND b.boot_id = l.owner_boot_id AND b.retirement_requested_at IS NULL AND b.retired_at IS NULL)
            SQL, ['namespace' => $namespace, 'boot' => $bootId, 'ttl' => $ttlSeconds]));

        return $epoch === false ? null : new DeploymentLease($namespace, $bootId, (int) $epoch);
    }

    /** The boot's lease when the boot renewed it within the lease's last term, retiring or not. */
    public function findUnexpired(string $namespace, string $bootId): ?DeploymentLease
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        $epoch = $this->transaction->run(fn (): mixed => $this->connection->fetchOne(<<<'SQL'
            SELECT epoch FROM worker_deployment_leases
            WHERE namespace = :namespace AND owner_boot_id = :boot AND state = 'active' AND expires_at > clock_timestamp()
            SQL, ['namespace' => $namespace, 'boot' => $bootId]));

        return $epoch === false ? null : new DeploymentLease($namespace, $bootId, (int) $epoch);
    }

    /** Whether the operator has asked to retire this boot; a denial for such a boot is no fault. */
    public function retirementRequested(string $namespace, string $bootId): bool
    {
        DeploymentLease::validateIdentity($namespace, $bootId);
        return $this->transaction->run(fn (): mixed => $this->connection->fetchOne(
            'SELECT 1 FROM worker_deployment_boots WHERE namespace = :namespace AND boot_id = :boot AND retirement_requested_at IS NOT NULL',
            ['namespace' => $namespace, 'boot' => $bootId],
        )) !== false;
    }

    public function renew(DeploymentLease $lease, int $ttlSeconds): bool
    {
        $this->validateTtl($ttlSeconds);
        return $this->transaction->run(function () use ($lease, $ttlSeconds): int {
            DeploymentNamespaceLock::acquire($this->connection, $lease->namespace);
            if ($this->connection->fetchOne('SELECT 1 FROM worker_deployment_boots WHERE namespace = :namespace AND boot_id = :boot AND retirement_requested_at IS NULL', ['namespace' => $lease->namespace, 'boot' => $lease->bootId]) === false) {
                return 0;
            }
            // Acquire the row lock before evaluating expiry. An UPDATE predicate
            // alone can be evaluated before waiting for an unchanged locked row.
            $params = ['namespace' => $lease->namespace, 'boot' => $lease->bootId, 'epoch' => $lease->epoch];
            if ($this->connection->fetchOne(<<<'SQL'
                SELECT namespace FROM worker_deployment_leases
                WHERE namespace = :namespace AND owner_boot_id = :boot AND epoch = :epoch AND state = 'active'
                FOR UPDATE
                SQL, $params) === false) {
                return 0;
            }
            return $this->connection->executeStatement(<<<'SQL'
                UPDATE worker_deployment_leases SET expires_at = clock_timestamp() + make_interval(secs => :ttl)
                WHERE namespace = :namespace AND owner_boot_id = :boot AND epoch = :epoch
                    AND state = 'active' AND expires_at > clock_timestamp()
                SQL, [...$params, 'ttl' => $ttlSeconds]);
        }) === 1;
    }

    private function validateTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds < 1 || $ttlSeconds > 3600) {
            throw new \InvalidArgumentException('Deployment lease TTL must be between one second and one hour.');
        }
    }
}

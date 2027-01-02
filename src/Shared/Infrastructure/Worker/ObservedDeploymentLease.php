<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** A boot's active lease as the database has it, and how long it lasts by the database's clock. */
#[Exclude]
final readonly class ObservedDeploymentLease
{
    private function __construct(public DeploymentLease $lease, public float $remainingSeconds)
    {
    }

    /** Null for a lease that ended or belongs to another boot, and for a boot that is to retire. Takes no lock. */
    public static function read(Connection $connection, string $namespace, string $bootId): ?self
    {
        $row = $connection->fetchAssociative(<<<'SQL'
            SELECT l.epoch, extract(epoch FROM l.expires_at - read.at) AS remaining
            FROM worker_deployment_leases l
            CROSS JOIN (SELECT clock_timestamp() AS at) read
            WHERE l.namespace = :namespace AND l.owner_boot_id = :boot AND l.state = 'active' AND l.expires_at > read.at
                AND EXISTS (SELECT 1 FROM worker_deployment_boots b WHERE b.namespace = l.namespace AND b.boot_id = l.owner_boot_id AND b.retirement_requested_at IS NULL AND b.retired_at IS NULL)
            SQL, ['namespace' => $namespace, 'boot' => $bootId]);

        return $row === false ? null : new self(new DeploymentLease($namespace, $bootId, (int) $row['epoch']), (float) $row['remaining']);
    }
}

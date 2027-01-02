<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Shared\Infrastructure\Doctrine\DedicatedConnectionFactory;
use App\Shared\Infrastructure\Worker\DeploymentLease;
use App\Shared\Infrastructure\Worker\WorkerLeaseCheck;
use App\Transcode\Application\DTO\MediaWorkerIdentity;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class DoctrineMediaWorkerAuthority implements MediaWorkerAuthorityInterface
{
    private WorkerLeaseCheck $check;

    public function __construct(Connection $connection, MediaWorkerIdentity $identity)
    {
        $this->check = new WorkerLeaseCheck(
            $connection,
            new DeploymentLease($identity->namespace, $identity->bootId, $identity->leaseEpoch),
            'Media requires active deployment authority.',
        );
    }

    public static function fromDsn(#[\SensitiveParameter] string $databaseUrl): self
    {
        return new self(DedicatedConnectionFactory::fromUrl($databaseUrl), MediaWorkerEnvironment::identity());
    }

    public function assertActive(): void
    {
        $this->check->assertActive();
    }
}

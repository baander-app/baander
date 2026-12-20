<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'companion_associations')]
#[ORM\UniqueConstraint(name: 'uniq_companion_associations_credential_hash', columns: ['credential_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_companion_associations_device_id', columns: ['device_id'])]
#[ORM\UniqueConstraint(name: 'uniq_companion_associations_id_user_id', columns: ['id', 'user_id'])]
#[ORM\Index(name: 'idx_companion_associations_user_id', columns: ['user_id'])]
final class CompanionAssociationEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $deviceId;

    #[ORM\Column(type: 'text')]
    private string $name;

    #[ORM\Column(type: 'text')]
    private string $credentialHash;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastSeenAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(
        Uuid $id,
        Uuid $userId,
        Uuid $deviceId,
        string $name,
        string $credentialHash,
        \DateTimeImmutable $createdAt,
    ) {
        $this->id = $id;
        $this->userId = $userId;
        $this->deviceId = $deviceId;
        $this->name = $name;
        $this->credentialHash = $credentialHash;
        $this->createdAt = $createdAt;
    }
}

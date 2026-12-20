<?php

declare(strict_types=1);

namespace App\Session\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'companion_pairing_codes')]
#[ORM\UniqueConstraint(name: 'uniq_companion_pairing_codes_code_hash', columns: ['code_hash'])]
#[ORM\Index(name: 'idx_companion_pairing_codes_user_id', columns: ['user_id'])]
final class CompanionPairingCodeEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'text')]
    private string $codeHash;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $consumedAt = null;

    public function __construct(Uuid $id, Uuid $userId, string $codeHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt)
    {
        $this->id = $id;
        $this->userId = $userId;
        $this->codeHash = $codeHash;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }
}

<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\Uuid;
use App\UserPreference\Domain\Model\EqProfileRecovery;
use App\Shared\Domain\Model\PublicId;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'eq_profile_recoveries')]
#[ORM\UniqueConstraint(name: 'uniq_eq_profile_recoveries_user_id_recovery_key', columns: ['user_id', 'recovery_key'])]
class EqProfileRecoveryEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $recoveryKey;

    #[ORM\Column(type: 'text')]
    private string $fingerprint;

    #[ORM\Column(type: 'text')]
    private string $profilePublicId;

    /** @var array{publicId: string, name: string, icon: string, deviceId: string|null, payload: array<array-key, mixed>, isDefault: bool, sortOrder: int, version: int, createdAt: string, updatedAt: string} */
    #[ORM\Column(type: 'jsonb')]
    private array $response;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(Uuid $userId, Uuid $recoveryKey, EqProfileRecovery $recovery)
    {
        $this->id = Uuid::generate();
        $this->userId = $userId;
        $this->recoveryKey = $recoveryKey;
        $this->fingerprint = $recovery->fingerprint;
        $this->profilePublicId = $recovery->profileId->toString();
        $this->response = $recovery->response;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function toRecovery(): EqProfileRecovery
    {
        return new EqProfileRecovery($this->fingerprint, PublicId::fromString($this->profilePublicId), $this->response);
    }
}

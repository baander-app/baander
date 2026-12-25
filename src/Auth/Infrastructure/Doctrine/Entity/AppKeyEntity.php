<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine\Entity;

use App\Auth\Domain\Model\AppKey;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'app_keys')]
#[ORM\UniqueConstraint(name: 'uniq_app_keys_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_app_keys_key_hash', columns: ['key_hash'])]
#[ORM\Index(name: 'idx_app_keys_user_id', columns: ['user_id'])]
class AppKeyEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'public_id')]
    private PublicId $publicId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'text')]
    private string $name;

    #[ORM\Column(type: 'text')]
    private string $keyHash;

    #[ORM\Column(type: 'text')]
    private string $keyCiphertext;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt;

    public function __construct(AppKey $key)
    {
        $this->id = $key->id;
        $this->publicId = $key->publicId;
        $this->userId = $key->userId;
        $this->name = $key->name;
        $this->keyHash = $key->hash;
        $this->keyCiphertext = $key->ciphertext;
        $this->createdAt = $key->createdAt;
        $this->lastUsedAt = $key->lastUsedAt;
    }

    public function toDomain(): AppKey
    {
        return new AppKey(
            $this->id,
            $this->publicId,
            $this->userId,
            $this->name,
            $this->keyHash,
            $this->keyCiphertext,
            $this->createdAt,
            $this->lastUsedAt,
        );
    }
}

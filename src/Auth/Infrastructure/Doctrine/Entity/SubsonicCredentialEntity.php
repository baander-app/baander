<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine\Entity;

use App\Auth\Domain\Model\SubsonicCredential;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'subsonic_credentials')]
#[ORM\UniqueConstraint(name: 'uniq_subsonic_credentials_user_id', columns: ['user_id'])]
class SubsonicCredentialEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'uuid')]
    private Uuid $userId;

    #[ORM\Column(type: 'text')]
    private string $passwordCiphertext;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Uuid $id,
        Uuid $userId,
        string $passwordCiphertext,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
    ) {
        $this->id = $id;
        $this->userId = $userId;
        $this->passwordCiphertext = $passwordCiphertext;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getPasswordCiphertext(): string
    {
        return $this->passwordCiphertext;
    }

    public function setPasswordCiphertext(string $passwordCiphertext): void
    {
        $this->passwordCiphertext = $passwordCiphertext;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }

    public function toDomain(): SubsonicCredential
    {
        return SubsonicCredential::reconstitute(
            $this->id,
            $this->userId,
            $this->passwordCiphertext,
            $this->createdAt,
            $this->updatedAt,
        );
    }
}

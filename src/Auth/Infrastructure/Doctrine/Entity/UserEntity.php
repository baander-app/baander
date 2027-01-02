<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'uniq_users_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_users_email', columns: ['email'])]
class UserEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;

    #[ORM\Column(type: 'public_id')]
    private PublicId $publicId;

    #[ORM\Column(type: 'text')]
    private string $name;

    /** Null for a guest account until the guest confirms an address. */
    #[ORM\Column(type: 'citext', nullable: true)]
    private ?string $email;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $emailVerifiedAt = null;

    /** The address a self-service change asked for; it becomes the email when its link is used. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $pendingEmail = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $password;

    /** The sealed TOTP secret (libsodium secretbox, nonce first); null while TOTP is off. */
    #[ORM\Column(type: 'binary', nullable: true)]
    private ?string $totpSecretCiphertext = null;

    /**
     * The last TOTP time step a login or verification spent. Only the conditional update in
     * UserRepository::spendTotpStep() writes it, so saving an aggregate never moves it back.
     */
    #[ORM\Column(type: 'bigint', nullable: true, insertable: false, updatable: false)]
    private ?int $totpLastUsedStep = null;

    /**
     * Incremented by every password change; tokens and codes record the value they were issued
     * under. Only UserRepository::advanceCredentialEpoch() writes it, so saving an aggregate never
     * moves it back.
     */
    #[ORM\Column(type: 'integer', insertable: false, updatable: false, options: ['default' => 0])]
    private int $credentialEpoch = 0;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    /** @var array<array-key, string> */
    #[ORM\Column(type: 'json', options: ['jsonb' => true, 'default' => '["ROLE_USER"]'])]
    private array $roles = ['ROLE_USER'];

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $disabled = false;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $guest = false;

    /** When a guest account's access ends; null for a guest that never expires and for every other account. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $guestExpiresAt = null;

    /** Written by UserRepository's statements alone, as the next one. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true, insertable: false, updatable: false)]
    private ?\DateTimeImmutable $deletionBeganAt = null;

    /** When somebody last worked on the deletion. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true, insertable: false, updatable: false)]
    private ?\DateTimeImmutable $deletionWorkedAt = null;

    /** @param array<array-key, string> $roles */
    public function __construct(
        PublicId $publicId,
        string $name,
        ?string $email,
        ?string $password,
        ?Uuid $id = null,
        array $roles = ['ROLE_USER'],
    ) {
        $this->id = $id ?? new Uuid();
        $this->publicId = $publicId;
        $this->name = $name;
        $this->email = $email;
        $this->password = $password;
        $this->roles = $roles;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->publicId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $this->email = $email;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getEmailVerifiedAt(): ?\DateTimeImmutable
    {
        return $this->emailVerifiedAt;
    }

    public function markEmailAsVerified(): void
    {
        $this->emailVerifiedAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function setEmailVerifiedAt(?\DateTimeImmutable $emailVerifiedAt): void
    {
        if ($emailVerifiedAt == $this->emailVerifiedAt) {
            return;
        }

        $this->emailVerifiedAt = $emailVerifiedAt;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getPendingEmail(): ?string
    {
        return $this->pendingEmail;
    }

    public function setPendingEmail(?string $pendingEmail): void
    {
        $this->pendingEmail = $pendingEmail;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(?string $password): void
    {
        $this->password = $password;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setTimestamps(\DateTimeImmutable $createdAt, \DateTimeImmutable $updatedAt): void
    {
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }

    public function getTotpSecretCiphertext(): ?string
    {
        return $this->totpSecretCiphertext;
    }

    public function getCredentialEpoch(): int
    {
        return $this->credentialEpoch;
    }

    public function setTotpSecretCiphertext(?string $totpSecretCiphertext): void
    {
        $this->totpSecretCiphertext = $totpSecretCiphertext;
    }

    /** @return array<array-key, string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    /** @param array<array-key, string> $roles */
    public function setRoles(array $roles): void
    {
        $this->roles = $roles;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function isBeingDeleted(): bool
    {
        return $this->deletionBeganAt !== null;
    }

    public function setDisabled(bool $disabled): void
    {
        $this->disabled = $disabled;
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function isGuest(): bool
    {
        return $this->guest;
    }

    public function getGuestExpiresAt(): ?\DateTimeImmutable
    {
        return $this->guestExpiresAt;
    }

    public function setGuest(bool $guest, ?\DateTimeImmutable $expiresAt): void
    {
        $this->guest = $guest;
        $this->guestExpiresAt = $expiresAt;
    }
}

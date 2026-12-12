<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class SecurityUser implements UserInterface, PasswordAuthenticatedUserInterface, AuthenticatedUserIdentityInterface
{
    /**
     * @param string[] $roles
     */
    public function __construct(
        private readonly string $id,
        /** Null for a guest account set up without an address. */
        private readonly ?string $email,
        /** Null for an account that signs in with passkeys only. */
        private readonly ?string $password,
        private array $roles = ['ROLE_USER'],
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function eraseCredentials(): void
    {
        // No sensitive data to clear beyond the password hash itself.
    }

    /** The email address, or the user's UUID for an account without one. */
    public function getUserIdentifier(): string
    {
        return $this->email ?? $this->id;
    }
}

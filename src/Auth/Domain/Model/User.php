<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model;

use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

final class User
{
    /** The roles a user can be assigned. */
    public const array ROLES = ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_SUPER_ADMIN'];

    private const ROLE_HIERARCHY = [
        'ROLE_SUPER_ADMIN' => ['ROLE_ADMIN', 'ROLE_USER'],
        'ROLE_ADMIN' => ['ROLE_USER'],
    ];

    private function __construct(
        private UserState $state,
    ) {
    }

    /**
     * Create a new user via registration.
     */
    public static function register(Email $email, string $hashedPassword, string $name): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Name cannot be empty.');
        }

        return new self(new UserState(
            id: new Uuid(),
            publicId: new PublicId(),
            name: $name,
            email: $email->toString(),
            password: $hashedPassword,
            totpSecretCiphertext: null,
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
            roles: ['ROLE_USER'],
        ));
    }

    /**
     * A guest account a super admin creates for a friend: verified, so the member routes answer
     * it, with only the user role and no address or password. The guest sets up a passkey or a
     * password through a setup link.
     */
    public static function createGuest(string $name, ?DateTimeImmutable $expiresAt): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Name cannot be empty.');
        }

        $now = new DateTimeImmutable();

        return new self(new UserState(
            id: new Uuid(),
            publicId: new PublicId(),
            name: $name,
            email: null,
            password: null,
            totpSecretCiphertext: null,
            createdAt: $now,
            updatedAt: $now,
            emailVerifiedAt: $now,
            roles: ['ROLE_USER'],
            guest: true,
            guestExpiresAt: $expiresAt,
        ));
    }

    /**
     * Reconstitute a User from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(UserState $state): self
    {
        return new self($state);
    }

    public function verifyEmail(): void
    {
        if ($this->isEmailVerified()) {
            return;
        }

        $this->state->emailVerifiedAt = new DateTimeImmutable();
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function changePassword(string $newHashedPassword): void
    {
        if ($newHashedPassword === $this->state->password) {
            return;
        }

        $this->state->password = $newHashedPassword;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Holds the address the user asked to change to. The account keeps its address, and that
     * address's verification, until confirmPendingEmail(); asking for the current address drops
     * the pending change.
     */
    public function requestEmailChange(Email $address): void
    {
        $pending = $this->hasEmail($address) ? null : $address->toString();
        if ($pending === $this->state->pendingEmail) {
            return;
        }

        $this->state->pendingEmail = $pending;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Makes the pending address the account's verified address; its owner has just used the
     * link sent to it. The caller checks that no other account uses it.
     *
     * @throws \LogicException when no change is pending
     */
    public function confirmPendingEmail(): void
    {
        $pending = $this->state->pendingEmail ?? throw new \LogicException('No email change is pending.');

        $now = new DateTimeImmutable();
        $this->state->email = $pending;
        $this->state->emailVerifiedAt = $now;
        $this->state->pendingEmail = null;
        $this->state->updatedAt = $now;
    }

    public function discardPendingEmail(): void
    {
        if ($this->state->pendingEmail === null) {
            return;
        }

        $this->state->pendingEmail = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * An operator's email change: it takes effect at once, counts as verified and replaces any
     * change the user had pending.
     */
    public function assignVerifiedEmail(Email $address): void
    {
        if ($this->hasEmail($address)) {
            return;
        }

        $now = new DateTimeImmutable();
        $this->state->email = $address->toString();
        $this->state->emailVerifiedAt = $now;
        $this->state->pendingEmail = null;
        $this->state->updatedAt = $now;
    }

    /**
     * A redeemed password reset proves control of the current address. On an address that was
     * never verified, the account may have been registered by someone else under it, so the
     * reset verifies the address, turns TOTP off and drops a pending email change; the caller
     * removes the account's passkeys and sessions in the same transaction.
     */
    public function claimByPasswordReset(): void
    {
        $this->verifyEmail();
        $this->state->totpSecretCiphertext = null;
        $this->state->pendingEmail = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function updateName(string $name): void
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Name cannot be empty.');
        }

        $this->state->name = $name;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getName(): string
    {
        return $this->state->name;
    }

    /** Null for a guest account until the guest confirms an address. */
    public function getEmail(): ?string
    {
        return $this->state->email;
    }

    /** The password hash; null when the account has no password. */
    public function getPassword(): ?string
    {
        return $this->state->password;
    }

    public function hasPassword(): bool
    {
        return $this->state->password !== null;
    }

    public function isGuest(): bool
    {
        return $this->state->guest;
    }

    /** When a guest account's access ends; null for a guest that never expires and for every other account. */
    public function getGuestExpiresAt(): ?DateTimeImmutable
    {
        return $this->state->guestExpiresAt;
    }

    public function isGuestExpiredAt(DateTimeImmutable $at): bool
    {
        return $this->state->guest && $this->state->guestExpiresAt !== null && $this->state->guestExpiresAt <= $at;
    }

    /**
     * Whether the account may no longer sign in, refresh or call the API at the given time: it is
     * disabled, or it is a guest whose expiry has passed. An expired guest stays enabled until the
     * expired-guest sweep disables it and revokes its sessions, so extending the guest first lets
     * those sessions work again.
     */
    public function isAccessEndedAt(DateTimeImmutable $at): bool
    {
        return $this->state->disabled || $this->isGuestExpiredAt($at);
    }

    /**
     * Gives a guest account the time again, counted from the later of now and its current
     * expiry, so extending a guest who still has time adds to it.
     *
     * @throws \LogicException when the account is not a guest account
     */
    public function extendGuestAccess(GuestAccountExpiry $expiry, DateTimeImmutable $now): void
    {
        if (!$this->state->guest) {
            throw new \LogicException('Only a guest account has an expiry.');
        }

        $current = $this->state->guestExpiresAt;
        $expiresAt = $expiry->after($current !== null && $current > $now ? $current : $now);
        if ($expiresAt == $current) {
            return;
        }

        $this->state->guestExpiresAt = $expiresAt;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Removes the password and the TOTP secret, so the account signs in with neither; a new
     * setup link does this, and the caller removes the passkeys and sessions with it.
     */
    public function removeSignInCredentials(): void
    {
        if ($this->state->password === null && $this->state->totpSecretCiphertext === null) {
            return;
        }

        $this->state->password = null;
        $this->state->totpSecretCiphertext = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getPendingEmail(): ?string
    {
        return $this->state->pendingEmail;
    }

    /**
     * The credential epoch as it was when this user was loaded. A login captures it from the
     * read that checked its credential; issuance compares it with the epoch under the row lock.
     */
    public function getCredentialEpoch(): int
    {
        return $this->state->credentialEpoch;
    }

    public function isEmailVerified(): bool
    {
        return $this->state->emailVerifiedAt !== null;
    }

    public function getEmailVerifiedAt(): ?DateTimeImmutable
    {
        return $this->state->emailVerifiedAt;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->state->updatedAt;
    }

    /** TOTP is on exactly when a sealed secret is stored, whether or not it can be opened. */
    public function hasTotp(): bool
    {
        return $this->state->totpSecretCiphertext !== null;
    }

    /** The sealed TOTP secret; only the application's TOTP cipher can open it. */
    public function getTotpSecretCiphertext(): ?string
    {
        return $this->state->totpSecretCiphertext;
    }

    public function enableTotp(string $secretCiphertext): void
    {
        $this->state->totpSecretCiphertext = $secretCiphertext;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function disableTotp(): void
    {
        $this->state->totpSecretCiphertext = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function disable(): void
    {
        $this->state->disabled = true;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function enable(): void
    {
        $this->state->disabled = false;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function isDisabled(): bool
    {
        return $this->state->disabled;
    }

    /** Whether the account is on its way out: disabled for good, and its rows go in parts. */
    public function isBeingDeleted(): bool
    {
        return $this->state->beingDeleted;
    }

    /**
     * Create a new user via operator action (CLI command).
     *
     * Unlike register(), this pre-verifies the email and accepts roles.
     */
    /** @param array<array-key, string> $roles */
    public static function createByOperator(Email $email, string $hashedPassword, string $name, array $roles): self
    {
        if (trim($name) === '') {
            throw new InvalidArgumentException('Name cannot be empty.');
        }

        return new self(new UserState(
            id: new Uuid(),
            publicId: new PublicId(),
            name: $name,
            email: $email->toString(),
            password: $hashedPassword,
            totpSecretCiphertext: null,
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
            emailVerifiedAt: new DateTimeImmutable(),
            roles: $roles,
        ));
    }

    /**
     * Get the user's assigned roles.
     */
    /** @return array<array-key, string> */
    public function getRoles(): array
    {
        return $this->state->roles;
    }

    /**
     * Replaces the assigned roles with the given ones. A repeated role counts once, and
     * the roles the user already has, in any order, change nothing.
     *
     * @param array<array-key, string> $roles
     *
     * @throws InvalidArgumentException when no role is given or a role is not one of ROLES
     */
    public function replaceRoles(array $roles): void
    {
        $roles = array_values(array_unique($roles));
        if ($roles === []) {
            throw new InvalidArgumentException('A user needs at least one role.');
        }

        foreach ($roles as $role) {
            if (!in_array($role, self::ROLES, true)) {
                throw new InvalidArgumentException(sprintf('Unknown role "%s". Allowed roles: %s.', $role, implode(', ', self::ROLES)));
            }
        }
        if ($this->state->guest && $roles !== ['ROLE_USER']) {
            throw new InvalidArgumentException('A guest account has only the ROLE_USER role.');
        }

        $current = $this->state->roles;
        $requested = $roles;
        sort($current);
        sort($requested);
        if ($current === $requested) {
            return;
        }

        $this->state->roles = $roles;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Check if the user has a given role, resolving the role hierarchy.
     *
     * An admin user (ROLE_ADMIN) will return true for ROLE_USER as well,
     * matching the hierarchy defined in security.yaml.
     */
    public function hasRole(string $role): bool
    {
        if (in_array($role, $this->state->roles, true)) {
            return true;
        }

        // Check if any of the user's roles inherit the requested role
        foreach ($this->state->roles as $assignedRole) {
            $inherited = self::ROLE_HIERARCHY[$assignedRole] ?? [];
            if (in_array($role, $inherited, true)) {
                return true;
            }
        }

        return false;
    }

    public function getState(): UserState
    {
        return $this->state;
    }

    private function hasEmail(Email $address): bool
    {
        return $this->state->email !== null && $address->equals(Email::fromString($this->state->email));
    }
}

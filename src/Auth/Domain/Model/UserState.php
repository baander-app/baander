<?php

declare(strict_types=1);

namespace App\Auth\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for User aggregate root.
 *
 * This class is mutable and should only be used by the aggregate root
 * and its repository implementation.
 */
final class UserState
{
    /** @param array<array-key, string> $roles */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public string $name,
        /** Null for a guest account until the guest confirms an address. */
        public ?string $email,
        /** The password hash; null while the account signs in only by passkey, or not at all. */
        public ?string $password,
        /** The TOTP secret sealed by the application's TOTP cipher; null while TOTP is off. */
        public ?string $totpSecretCiphertext,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $emailVerifiedAt = null,
        public array $roles = ['ROLE_USER'],
        public bool $disabled = false,
        /** An address the user asked to change to; it replaces the email only once its link is used. */
        public ?string $pendingEmail = null,
        /**
         * Incremented by every password change; a token, chain or code issued under an earlier
         * value no longer counts. Only the repository moves it.
         */
        public readonly int $credentialEpoch = 0,
        public bool $guest = false,
        /** When a guest account's access ends; null for a guest that never expires and for every other account. */
        public ?DateTimeImmutable $guestExpiresAt = null,
        /** Whether the account is being deleted. It is disabled then, for good. Only the repository sets it. */
        public readonly bool $beingDeleted = false,
    ) {
    }
}

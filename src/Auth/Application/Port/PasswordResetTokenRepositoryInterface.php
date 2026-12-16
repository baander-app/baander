<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Shared\Domain\Model\Uuid;

/**
 * Stores each user's single outstanding password reset token.
 *
 * Implementations keep only a hash of the token. A token belongs to the user it was issued
 * to and is removed with that user.
 */
interface PasswordResetTokenRepositoryInterface
{
    /**
     * Stores a newly issued token for the user, replacing any token issued earlier.
     */
    public function issue(Uuid $userId, string $token, \DateTimeImmutable $expiresAt): void;

    /**
     * The user the token was issued to, read without a lock, or null when no such token exists.
     * The caller locks that user's row before it redeems the token.
     */
    public function ownerOf(string $token): ?Uuid;

    /**
     * Removes the user's token and reports whether it was still valid at $at: false when the
     * user holds no such token or it expired at or before $at. A token can be redeemed only once.
     */
    public function redeem(string $token, Uuid $userId, \DateTimeImmutable $at): bool;

    /**
     * Removes the user's outstanding token, if any.
     */
    public function revokeForUser(Uuid $userId): void;
}

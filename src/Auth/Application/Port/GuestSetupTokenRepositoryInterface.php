<?php

declare(strict_types=1);

namespace App\Auth\Application\Port;

use App\Auth\Application\DTO\GuestSetupTokenRecord;
use App\Shared\Domain\Model\Uuid;

/**
 * Stores each guest's single setup token. Implementations keep only a hash of the token, and
 * keep a used token, so its link can say that it was used. A token is removed with its user.
 */
interface GuestSetupTokenRepositoryInterface
{
    /** Stores a newly issued token for the user, replacing the token issued earlier, used or not. */
    public function issue(Uuid $userId, string $token, \DateTimeImmutable $expiresAt): void;

    /** The stored token with this value; null when no user has it. */
    public function find(string $token): ?GuestSetupTokenRecord;

    /**
     * Marks the user's token used, in one statement. False when the user's token has another
     * value, was used already or expired at or before $at.
     */
    public function spend(Uuid $userId, string $token, \DateTimeImmutable $at): bool;
}

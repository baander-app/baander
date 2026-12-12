<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Shared\Application\Exception\InvalidInputException;

/** More time for a guest: POST /api/admin/users/{publicId}/extend and `app:user:guest:extend`. */
final readonly class ExtendGuestAccountCommand
{
    public function __construct(
        /** The guest's public ID or email address. */
        public string $identifier,
        public GuestAccountExpiry $expiry,
    ) {
    }

    /** @throws InvalidInputException when the expiry is not day, week, month or never */
    public static function fromInput(string $identifier, string $expiry): self
    {
        return new self($identifier, GuestExpiryInput::parse($expiry));
    }
}

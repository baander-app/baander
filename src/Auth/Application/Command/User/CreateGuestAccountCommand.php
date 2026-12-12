<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Shared\Application\Exception\InvalidInputException;

/** A super admin's new guest account: POST /api/admin/users/guests and `app:user:guest:create`. */
final readonly class CreateGuestAccountCommand
{
    /** @param list<string> $libraries public IDs or slugs of the libraries the guest may see */
    public function __construct(
        public string $name,
        public GuestAccountExpiry $expiry,
        public array $libraries = [],
    ) {
    }

    /**
     * @param list<string> $libraries
     *
     * @throws InvalidInputException when the expiry is not day, week, month or never
     */
    public static function fromInput(string $name, string $expiry, array $libraries = []): self
    {
        return new self($name, GuestExpiryInput::parse($expiry), $libraries);
    }
}

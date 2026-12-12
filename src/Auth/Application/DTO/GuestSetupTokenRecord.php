<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A stored setup token: the guest it sets up, until when, and when it was used. */
final readonly class GuestSetupTokenRecord
{
    public function __construct(
        public Uuid $userId,
        public DateTimeImmutable $expiresAt,
        public ?DateTimeImmutable $usedAt,
    ) {
    }

    /** Null while the token can still set the account up. A used token says so even once it has expired. */
    public function refusalAt(DateTimeImmutable $at): ?GuestSetupRefusal
    {
        return match (true) {
            $this->usedAt !== null => GuestSetupRefusal::Used,
            $this->expiresAt <= $at => GuestSetupRefusal::Expired,
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use DateTimeImmutable;

/** What the setup page shows before the friend chooses a passkey or a password. */
final readonly class GuestSetupInvitation
{
    public function __construct(
        public string $name,
        public DateTimeImmutable $linkExpiresAt,
    ) {
    }
}

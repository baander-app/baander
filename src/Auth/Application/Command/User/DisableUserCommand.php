<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

final readonly class DisableUserCommand
{
    public function __construct(
        private string $identifier,
        /** When set, the account is disabled only if it is a guest whose expiry is at or before this time. */
        private ?\DateTimeImmutable $onlyIfGuestExpiredAt = null,
    ) {
    }

    public function getIdentifier(): string
    {
        return $this->identifier;
    }

    public function getOnlyIfGuestExpiredAt(): ?\DateTimeImmutable
    {
        return $this->onlyIfGuestExpiredAt;
    }
}

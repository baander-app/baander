<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

/** Registration options for a guest's first passkey, authorized by the setup token. */
final readonly class StartGuestPasskeySetupCommand
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
    ) {
    }
}

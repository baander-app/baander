<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/** What an authenticator app needs to add the account: the new secret and the name it shows for it. */
final readonly class TotpSetup
{
    public function __construct(
        /** Base32-encoded. */
        public string $secret,
        /** The confirmed email address, else the display name; never contains a colon. */
        public string $accountLabel,
    ) {
    }
}

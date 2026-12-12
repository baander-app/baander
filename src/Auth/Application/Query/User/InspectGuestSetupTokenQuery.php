<?php

declare(strict_types=1);

namespace App\Auth\Application\Query\User;

/** What the setup page shows for its token; spends nothing. */
final readonly class InspectGuestSetupTokenQuery
{
    public function __construct(
        #[\SensitiveParameter]
        public string $token,
    ) {
    }
}

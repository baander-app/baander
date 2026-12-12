<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

use App\Auth\Domain\Model\User;

/** The first session a completed setup starts, and the account as the setup left it. */
final readonly class GuestSetupSession
{
    public function __construct(
        public TokenResponseDTO $tokens,
        public User $user,
    ) {
    }
}

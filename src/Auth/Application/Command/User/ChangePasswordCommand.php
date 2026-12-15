<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Auth\Application\DTO\StepUpProof;

/**
 * A signed-in user changes their own password, confirmed by a step-up proof. Operators set
 * passwords with SetUserPasswordCommand instead.
 */
final readonly class ChangePasswordCommand
{
    public function __construct(
        public string $userId,
        public StepUpProof $stepUp,
        #[\SensitiveParameter]
        public string $newPassword,
        /** The access token the request was made with; its session stays signed in. */
        public ?string $currentAccessTokenId = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\User;

use App\Auth\Application\DTO\StepUpProof;

/**
 * A signed-in user changes their own email address, confirmed by a step-up proof. Operators
 * change addresses with ChangeEmailCommand instead.
 */
final readonly class ChangeOwnEmailCommand
{
    public function __construct(
        public string $userId,
        public string $email,
        public StepUpProof $stepUp,
    ) {
    }
}

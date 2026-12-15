<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\Totp;

use App\Auth\Application\DTO\StepUpProof;

/**
 * Generates a TOTP secret for a user without TOTP, confirmed by a step-up proof; the handler
 * returns the secret. A user with TOTP on is refused before the proof is checked, so a
 * password proof never needs a code here.
 */
final readonly class StartTotpSetupCommand
{
    public function __construct(
        private string $userId,
        private StepUpProof $stepUp,
    ) {
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function getStepUp(): StepUpProof
    {
        return $this->stepUp;
    }
}

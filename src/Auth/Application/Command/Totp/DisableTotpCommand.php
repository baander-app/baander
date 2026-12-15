<?php

declare(strict_types=1);

namespace App\Auth\Application\Command\Totp;

use App\Auth\Application\DTO\StepUpProof;

/**
 * A signed-in user turns their own TOTP off, confirmed by a step-up proof. Operators turn it
 * off with ResetUserTotpCommand instead.
 */
final readonly class DisableTotpCommand
{
    public function __construct(
        private string $userId,
        private StepUpProof $stepUp,
        /** The access token the request was made with; its session stays signed in. */
        private ?string $currentAccessTokenId = null,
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

    public function getCurrentAccessTokenId(): ?string
    {
        return $this->currentAccessTokenId;
    }
}

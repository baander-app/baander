<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/** The current password, plus a current TOTP code when TOTP is on. */
final readonly class PasswordStepUp implements StepUpProof
{
    public function __construct(
        #[\SensitiveParameter]
        public string $password,
        #[\SensitiveParameter]
        public ?string $totpCode = null,
    ) {
    }
}

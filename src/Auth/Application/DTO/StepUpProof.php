<?php

declare(strict_types=1);

namespace App\Auth\Application\DTO;

/**
 * What a signed-in user presents to confirm one sensitive change of their own: the current
 * password with a TOTP code when TOTP is on, or an assertion from one of their passkeys.
 *
 * @phpstan-sealed PasswordStepUp|PasskeyStepUp
 */
interface StepUpProof
{
}

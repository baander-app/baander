<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Passkey;

use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\When;

/**
 * A password-side field of a step-up request that is never required, so that a missing one gets
 * the answer of a wrong one, but is refused beside a `passkey` proof. The request's passkey
 * property must be named `passkey`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class BlankBesidePasskey extends Compound
{
    /** @return list<When> */
    protected function getConstraints(array $options): array
    {
        return [new When('this.passkey !== null', constraints: [new Blank(message: StepUpPasskeyRequest::ONE_PROOF)])];
    }
}

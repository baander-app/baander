<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Passkey;

use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Compound;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\When;

/**
 * The current password of a step-up request: required without a `passkey` proof and refused
 * beside one. The request's passkey property must be named `passkey`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD)]
final class CurrentPasswordUnlessPasskey extends Compound
{
    /** @return list<When> */
    protected function getConstraints(array $options): array
    {
        return [new When(
            'this.passkey === null',
            constraints: [new NotBlank(message: 'Current password is required.')],
            otherwise: [new Blank(message: StepUpPasskeyRequest::ONE_PROOF)],
        )];
    }
}

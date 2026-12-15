<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Email as EmailConstraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Constraints\When;

#[OA\Schema(
    type: 'object',
    properties: [
        'email' => new OA\Schema(
            type: 'string',
            format: 'email',
            example: 'alice@example.com',
            default: '',
        ),
        'currentPassword' => new OA\Schema(
            description: 'The current password; needed unless `passkey` is given',
            type: 'string',
            example: '********',
            default: '',
        ),
        'totpCode' => new OA\Schema(
            description: 'A current TOTP code; needed with `currentPassword` when TOTP is on',
            type: 'string',
            nullable: true,
            example: '123456',
            default: null,
        ),
        'passkey' => new OA\Schema(ref: StepUpPasskeyRequest::class, nullable: true),
    ],
    required: ['email'],
    component: 'ChangeEmailRequest',
)]
final readonly class ChangeEmailRequest
{
    public function __construct(
        #[NotBlank(message: 'Email is required.')]
        #[EmailConstraint(message: 'Please provide a valid email address.')]
        public string $email = '',

        #[When('this.passkey === null', constraints: [new NotBlank(message: 'Current password is required.')], otherwise: [new Blank(message: StepUpPasskeyRequest::ONE_PROOF)])]
        public string $currentPassword = '',

        // Optional on purpose: a missing code gets the same answer as a wrong password.
        #[When('this.passkey !== null', constraints: [new Blank(message: StepUpPasskeyRequest::ONE_PROOF)])]
        public ?string $totpCode = null,

        #[Valid]
        public ?StepUpPasskeyRequest $passkey = null,
    ) {
    }

    public function stepUp(): StepUpProof
    {
        return $this->passkey?->proof() ?? new PasswordStepUp($this->currentPassword, $this->totpCode);
    }
}

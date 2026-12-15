<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Blank;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Constraints\When;

#[OA\Schema(
    type: 'object',
    properties: [
        'currentPassword' => new OA\Schema(
            description: 'The current password; needed unless `passkey` is given',
            type: 'string',
            example: '********',
            default: '',
        ),
        'newPassword' => new OA\Schema(
            type: 'string',
            minLength: 8,
            maxLength: 255,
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
    required: ['newPassword'],
    component: 'ChangePasswordRequest',
)]
final readonly class ChangePasswordRequest
{
    public function __construct(
        #[When('this.passkey === null', constraints: [new NotBlank(message: 'Current password is required.')], otherwise: [new Blank(message: StepUpPasskeyRequest::ONE_PROOF)])]
        public string $currentPassword = '',

        #[NotBlank(message: 'New password is required.')]
        #[Length(min: 8, max: 255, minMessage: 'Password must be at least {{ limit }} characters.')]
        public string $newPassword = '',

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

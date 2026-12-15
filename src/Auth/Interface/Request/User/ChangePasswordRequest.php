<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\BlankBesidePasskey;
use App\Auth\Interface\Request\Passkey\CurrentPasswordUnlessPasskey;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Valid;

#[OA\Schema(
    type: 'object',
    properties: [
        'currentPassword' => new OA\Schema(
            description: StepUpPasskeyRequest::CURRENT_PASSWORD,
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
            description: StepUpPasskeyRequest::TOTP_CODE,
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
        #[CurrentPasswordUnlessPasskey]
        public string $currentPassword = '',

        #[NotBlank(message: 'New password is required.')]
        #[Length(min: 8, max: 255, minMessage: 'Password must be at least {{ limit }} characters.')]
        public string $newPassword = '',

        #[BlankBesidePasskey]
        public ?string $totpCode = null,

        #[Valid]
        public ?StepUpPasskeyRequest $passkey = null,
    ) {
    }

    public function stepUp(): StepUpProof
    {
        return StepUpPasskeyRequest::stepUpOf($this->passkey, $this->currentPassword, $this->totpCode);
    }
}

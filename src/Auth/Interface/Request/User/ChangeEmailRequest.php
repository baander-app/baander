<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\BlankBesidePasskey;
use App\Auth\Interface\Request\Passkey\CurrentPasswordUnlessPasskey;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Email as EmailConstraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Valid;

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
            description: StepUpPasskeyRequest::CURRENT_PASSWORD,
            type: 'string',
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
    required: ['email'],
    component: 'ChangeEmailRequest',
)]
final readonly class ChangeEmailRequest
{
    public function __construct(
        #[NotBlank(message: 'Email is required.')]
        #[EmailConstraint(message: 'Please provide a valid email address.')]
        public string $email = '',

        #[CurrentPasswordUnlessPasskey]
        public string $currentPassword = '',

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

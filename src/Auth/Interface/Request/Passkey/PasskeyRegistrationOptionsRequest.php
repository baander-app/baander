<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Passkey;

use App\Auth\Application\DTO\StepUpProof;
use OpenApi\Spec as OA;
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
        'totpCode' => new OA\Schema(
            description: StepUpPasskeyRequest::TOTP_CODE,
            type: 'string',
            nullable: true,
            example: '123456',
            default: null,
        ),
        'passkey' => new OA\Schema(ref: StepUpPasskeyRequest::class, nullable: true),
    ],
    component: 'PasskeyRegistrationOptionsRequest',
)]
final readonly class PasskeyRegistrationOptionsRequest
{
    public function __construct(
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

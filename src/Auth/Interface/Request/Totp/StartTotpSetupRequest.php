<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Totp;

use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\CurrentPasswordUnlessPasskey;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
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
        'passkey' => new OA\Schema(ref: StepUpPasskeyRequest::class, nullable: true),
    ],
    component: 'StartTotpSetupRequest',
)]
final readonly class StartTotpSetupRequest
{
    public function __construct(
        #[CurrentPasswordUnlessPasskey]
        public string $currentPassword = '',
        #[Valid]
        public ?StepUpPasskeyRequest $passkey = null,
    ) {
    }

    public function stepUp(): StepUpProof
    {
        return StepUpPasskeyRequest::stepUpOf($this->passkey, $this->currentPassword);
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Totp;

use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\BlankBesidePasskey;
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
        'totpCode' => new OA\Schema(
            description: 'A current TOTP code; needed with `currentPassword`',
            type: 'string',
            nullable: true,
            example: '123456',
            default: null,
        ),
        'passkey' => new OA\Schema(ref: StepUpPasskeyRequest::class, nullable: true),
    ],
    component: 'DisableTotpRequest',
)]
final readonly class DisableTotpRequest
{
    /*
     * The password and the code are not required on purpose: a missing one gets the same
     * answer as a wrong one, so turning TOTP off from a session without the password reveals
     * nothing. Only a request that also gives a passkey is invalid.
     */
    public function __construct(
        #[BlankBesidePasskey]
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

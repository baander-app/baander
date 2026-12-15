<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\Totp;

use App\Auth\Application\DTO\PasswordStepUp;
use App\Auth\Application\DTO\StepUpProof;
use App\Auth\Interface\Request\Passkey\StepUpPasskeyRequest;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Blank;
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
        'passkey' => new OA\Schema(ref: StepUpPasskeyRequest::class, nullable: true),
    ],
    component: 'StartTotpSetupRequest',
)]
final readonly class StartTotpSetupRequest
{
    public function __construct(
        #[When('this.passkey === null', constraints: [new NotBlank(message: 'Current password is required.')], otherwise: [new Blank(message: StepUpPasskeyRequest::ONE_PROOF)])]
        public string $currentPassword = '',
        #[Valid]
        public ?StepUpPasskeyRequest $passkey = null,
    ) {
    }

    public function stepUp(): StepUpProof
    {
        return $this->passkey?->proof() ?? new PasswordStepUp($this->currentPassword);
    }
}

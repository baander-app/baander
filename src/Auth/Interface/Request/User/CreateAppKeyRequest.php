<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use App\Auth\Application\Command\AppKey\CreateAppKeyCommand;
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
        'name' => new OA\Schema(
            description: 'What the member calls the app or the device the key is for',
            type: 'string',
            minLength: 1,
            maxLength: CreateAppKeyCommand::NAME_LENGTH,
            example: 'Phone',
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
    required: ['name'],
    component: 'CreateAppKeyRequest',
)]
final readonly class CreateAppKeyRequest
{
    public function __construct(
        #[NotBlank(message: 'Name is required.', normalizer: 'trim')]
        #[Length(max: CreateAppKeyCommand::NAME_LENGTH)]
        public string $name = '',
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

<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

#[OA\Schema(
    type: 'object',
    properties: [
        'token' => new OA\Schema(
            description: 'The token from the setup link\'s fragment',
            type: 'string',
            maxLength: 255,
            default: '',
        ),
        'challengeKey' => new OA\Schema(
            description: 'Key returned by /api/auth/guest-setup/passkey/options',
            type: 'string',
            default: '',
        ),
        'response' => new OA\Schema(
            description: 'WebAuthn attestation from navigator.credentials.create()',
            type: 'object',
            default: [],
        ),
        'name' => new OA\Schema(
            description: 'A name for the passkey',
            type: 'string',
            maxLength: 255,
            default: 'Passkey',
        ),
    ],
    required: ['token', 'challengeKey', 'response'],
    component: 'GuestPasskeySetupRequest',
)]
final readonly class GuestPasskeySetupRequest
{
    /** @param array<string, mixed> $response */
    public function __construct(
        #[NotBlank(message: 'Token is required.')]
        #[Length(max: 255)]
        public string $token = '',

        #[NotBlank(message: 'Challenge key is required.')]
        public string $challengeKey = '',

        #[NotBlank(message: 'Response is required.')]
        public array $response = [],

        #[NotBlank(message: 'Name is required.', normalizer: 'trim')]
        #[Length(max: 255)]
        public string $name = 'Passkey',
    ) {
    }
}

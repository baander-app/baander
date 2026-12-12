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
    ],
    required: ['token'],
    component: 'GuestSetupTokenRequest',
)]
final readonly class GuestSetupTokenRequest
{
    public function __construct(
        #[NotBlank(message: 'Token is required.')]
        #[Length(max: 255)]
        public string $token = '',
    ) {
    }
}

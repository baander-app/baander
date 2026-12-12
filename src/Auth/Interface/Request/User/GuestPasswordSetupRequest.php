<?php

declare(strict_types=1);

namespace App\Auth\Interface\Request\User;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints\Email;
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
        'email' => new OA\Schema(
            description: 'The address the guest signs in with once its verification link is used',
            type: 'string',
            format: 'email',
            default: '',
        ),
        'password' => new OA\Schema(
            type: 'string',
            minLength: 8,
            maxLength: 255,
            example: '********',
            default: '',
        ),
    ],
    required: ['token', 'email', 'password'],
    component: 'GuestPasswordSetupRequest',
)]
final readonly class GuestPasswordSetupRequest
{
    public function __construct(
        #[NotBlank(message: 'Token is required.')]
        #[Length(max: 255)]
        public string $token = '',

        #[NotBlank(message: 'Email is required.')]
        #[Email]
        #[Length(max: 255)]
        public string $email = '',

        #[NotBlank(message: 'Password is required.')]
        #[Length(min: 8, max: 255, minMessage: 'Password must be at least {{ limit }} characters.')]
        public string $password = '',
    ) {
    }
}

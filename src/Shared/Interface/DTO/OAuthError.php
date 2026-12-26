<?php

declare(strict_types=1);

namespace App\Shared\Interface\DTO;

use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'OAuth2 error response',
    type: 'object',
    properties: [
        'error' => new OA\Schema(type: 'string', example: 'invalid_grant'),
        'error_description' => new OA\Schema(type: 'string', example: 'The provided authorization code is invalid.'),
        'error_uri' => new OA\Schema(type: 'string', nullable: true),
        'reason' => new OA\Schema(
            description: 'What is wrong with a DPoP proof that another nonce does not mend: the clock of the device or the server, or an address that the server does not have. Omitted for any other error.',
            type: 'string',
            enum: ['dpop_wrong_time', 'dpop_foreign_address'],
        ),
    ],
    required: ['error', 'error_description'],
    component: 'OAuthError',
)]
final readonly class OAuthError
{
}

<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Application\DTO\GuestSetupLink;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A guest account and the setup link a super admin hands to the friend',
    type: 'object',
    properties: [
        'user' => new OA\Schema(ref: AdminUserResource::class),
        'setupUrl' => new OA\Schema(
            description: 'Opens the setup page, where the friend chooses a passkey or a password; it works once',
            type: 'string',
            format: 'uri',
        ),
        'setupLinkExpiresAt' => new OA\Schema(
            description: 'When the link stops working, 24 hours after it was issued',
            type: 'string',
            format: 'date-time',
        ),
    ],
    required: ['user', 'setupUrl', 'setupLinkExpiresAt'],
    component: 'GuestSetupLinkResource',
)]
final class GuestSetupLinkResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof GuestSetupLink);

        return [
            'user' => AdminUserResource::from($source->user),
            'setupUrl' => $source->url,
            'setupLinkExpiresAt' => $source->expiresAt->format(\DateTimeInterface::ATOM),
        ];
    }
}

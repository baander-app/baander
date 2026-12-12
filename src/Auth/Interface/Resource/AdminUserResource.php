<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(description: 'Display name', type: 'string'),
        'email' => new OA\Schema(
            description: 'Email address; null for a guest account set up without one',
            type: 'string',
            format: 'email',
            nullable: true,
        ),
        'emailVerifiedAt' => new OA\Schema(
            description: 'When the email was verified',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'roles' => new OA\Schema(
            description: 'Assigned roles',
            type: 'array',
            items: new OA\Schema(type: 'string'),
        ),
        'disabled' => new OA\Schema(description: 'Whether the account is disabled', type: 'boolean'),
        'guest' => new OA\Schema(description: 'Whether this is a guest account, which a super admin created for a friend', type: 'boolean'),
        'guestExpiresAt' => new OA\Schema(
            description: 'When the guest account is disabled; null for a member, or a guest account that never expires',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'name', 'email', 'roles', 'disabled', 'guest', 'guestExpiresAt', 'createdAt', 'updatedAt'],
    component: 'AdminUserResource',
)]
final class AdminUserResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof User);

        return [
            'publicId' => $source->getPublicId()->toString(),
            'name' => $source->getName(),
            'email' => $source->getEmail(),
            'emailVerifiedAt' => $source->getEmailVerifiedAt()?->format(\DateTimeInterface::ATOM),
            'roles' => $source->getRoles(),
            'disabled' => $source->isDisabled(),
            'guest' => $source->isGuest(),
            'guestExpiresAt' => $source->getGuestExpiresAt()?->format(\DateTimeInterface::ATOM),
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt' => $source->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}

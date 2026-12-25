<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Domain\Model\AppKey;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'name' => new OA\Schema(description: 'What the member calls the app or the device', type: 'string', example: 'Phone'),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'lastUsedAt' => new OA\Schema(
            description: 'When an app last signed in with the key, up to one hour behind; null when none has',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
    ],
    required: ['publicId', 'name', 'createdAt', 'lastUsedAt'],
    component: 'AppKeyResource',
)]
final class AppKeyResource extends AbstractResource
{
    /** @return array{publicId: string, name: string, createdAt: string, lastUsedAt: string|null} */
    public static function from(mixed $source): array
    {
        assert($source instanceof AppKey);

        return [
            'publicId' => $source->publicId->toString(),
            'name' => $source->name,
            'createdAt' => $source->createdAt->format(\DateTimeInterface::ATOM),
            'lastUsedAt' => $source->lastUsedAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}

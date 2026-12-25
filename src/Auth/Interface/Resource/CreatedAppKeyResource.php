<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Application\DTO\CreatedAppKey;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'name' => new OA\Schema(type: 'string', example: 'Phone'),
        'key' => new OA\Schema(
            description: 'The key, which no other answer returns',
            type: 'string',
            example: 'x7k2m-9qwer-4tyh8-z3cvb-n5p6d',
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'name', 'key', 'createdAt'],
    component: 'CreatedAppKeyResource',
)]
final class CreatedAppKeyResource extends AbstractResource
{
    /** @return array{publicId: string, name: string, key: string, createdAt: string} */
    public static function from(mixed $source): array
    {
        assert($source instanceof CreatedAppKey);

        return [
            'publicId' => $source->key->publicId->toString(),
            'name' => $source->key->name,
            'key' => $source->secret->toString(),
            'createdAt' => $source->key->createdAt->format(\DateTimeInterface::ATOM),
        ];
    }
}

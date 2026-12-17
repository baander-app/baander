<?php

declare(strict_types=1);

namespace App\Radio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'userId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'sourceId' => new OA\Schema(
            description: 'The public ID of the radio source whose stations the subscription syncs',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'countryCode' => new OA\Schema(type: 'string'),
        'lastSyncedAt' => new OA\Schema(
            description: 'When the country\'s stations were last synced; null until the first sync',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'userId', 'sourceId', 'countryCode', 'lastSyncedAt', 'createdAt'],
    component: 'CountrySubscriptionResource',
)]
final class CountrySubscriptionResource extends AbstractResource
{
    /** Takes a subscription as CountrySubscriptionPortInterface returns it. */
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'publicId' => $source['publicId'],
            'userId' => $source['userId'],
            'sourceId' => $source['sourceId'],
            'countryCode' => $source['countryCode'],
            'lastSyncedAt' => $source['lastSyncedAt'],
            'createdAt' => $source['createdAt'],
        ];
    }
}

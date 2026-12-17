<?php

declare(strict_types=1);

namespace App\Radio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'userId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'stationId' => new OA\Schema(
            description: 'The station public ID; GET /api/radio/stations?publicIds= reads the station',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'starredAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['userId', 'stationId', 'starredAt'],
    component: 'StarredStationResource',
)]
final class StarredStationResource extends AbstractResource
{
    /** Takes a starred station as StarredStationPortInterface returns it. */
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'userId' => $source['userId'],
            'stationId' => $source['stationId'],
            'starredAt' => $source['starredAt'],
        ];
    }
}

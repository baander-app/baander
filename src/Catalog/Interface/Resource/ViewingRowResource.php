<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'titleKind' => new OA\Schema(type: 'string', enum: ['movie', 'episode']),
        'titleId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'videoId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN),
        'title' => new OA\Schema(type: 'string'),
        'posterUrl' => new OA\Schema(type: 'string', nullable: true),
        'seriesTitle' => new OA\Schema(type: 'string', nullable: true),
        'seasonNumber' => new OA\Schema(type: 'integer', nullable: true),
        'episodeNumber' => new OA\Schema(type: 'integer', nullable: true),
        'positionSeconds' => new OA\Schema(type: 'number', minimum: 0),
        'lastPlayedAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
    ],
    required: ['titleKind', 'titleId', 'videoId', 'title', 'posterUrl', 'seriesTitle', 'seasonNumber', 'episodeNumber', 'positionSeconds', 'lastPlayedAt', 'expiresAt'],
    component: 'ViewingRowResource',
)]
final class ViewingRowResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return array_intersect_key($source, array_flip(['titleKind', 'titleId', 'videoId', 'title', 'posterUrl', 'seriesTitle', 'seasonNumber', 'episodeNumber', 'positionSeconds', 'lastPlayedAt', 'expiresAt']));
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'enabled' => new OA\Schema(type: 'boolean'),
        'seasons' => new OA\Schema(type: 'array', items: new OA\Schema(
            type: 'object',
            properties: [
                'seasonId' => new OA\Schema(type: 'string', format: 'uuid'),
                'seasonNumber' => new OA\Schema(type: 'integer'),
                'seriesTitle' => new OA\Schema(type: 'string'),
            ],
            required: ['seasonId', 'seasonNumber', 'seriesTitle'],
        )),
    ],
    required: ['enabled', 'seasons'],
    component: 'IntroSettingsResource',
)]
final class IntroSettingsResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'enabled' => $source['enabled'],
            'seasons' => $source['seasons'],
        ];
    }
}

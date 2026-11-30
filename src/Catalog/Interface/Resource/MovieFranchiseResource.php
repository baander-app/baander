<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'collectionId' => new OA\Schema(type: 'integer'),
        'name' => new OA\Schema(type: 'string'),
        'count' => new OA\Schema(type: 'integer'),
        'posterUrl' => new OA\Schema(type: 'string', nullable: true),
        'movies' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieResource::class)),
    ],
    required: ['collectionId', 'name', 'count', 'posterUrl', 'movies'],
    component: 'MovieFranchiseResource',
)]
final class MovieFranchiseResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return MovieGroupResource::from($source['franchise']) + [
            'movies' => MovieResource::collection($source['movies']->getItems()),
        ];
    }
}

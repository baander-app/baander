<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'featured' => new OA\Schema(ref: MovieResource::class, nullable: true),
        'recentlyAdded' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieResource::class)),
        'genres' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieGroupResource::class)),
        'franchises' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieGroupResource::class)),
    ],
    required: ['featured', 'recentlyAdded', 'genres', 'franchises'],
    component: 'MovieDiscoveryResource',
)]
final class MovieDiscoveryResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'featured' => $source['featured'] === null ? null : MovieResource::from($source['featured']),
            'recentlyAdded' => MovieResource::collection($source['recentlyAdded']),
            'genres' => MovieGroupResource::collection($source['genres']),
            'franchises' => MovieGroupResource::collection($source['franchises']),
        ];
    }
}

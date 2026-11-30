<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Catalog\Application\Port\MovieSearchReadInterface;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

/** @phpstan-import-type MovieSearchGroups from MovieSearchReadInterface */
#[OA\Schema(
    type: 'object',
    properties: [
        'movies' => new OA\Schema(type: 'array', items: new OA\Schema(ref: MovieResource::class)),
        'people' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PersonResource::class)),
        'franchises' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'collectionId' => new OA\Schema(type: 'integer'),
                    'name' => new OA\Schema(type: 'string'),
                    'count' => new OA\Schema(type: 'integer'),
                    'posterUrl' => new OA\Schema(type: 'string', nullable: true),
                ],
                required: ['collectionId', 'name', 'count', 'posterUrl'],
            ),
        ),
        'collections' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PersonalMovieCollectionSummaryResource::class)),
    ],
    required: ['movies', 'people', 'franchises', 'collections'],
    component: 'MovieSearchResource',
)]
final class MovieSearchResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));
        /** @var MovieSearchGroups $source */
        return [
            'movies' => MovieResource::collection($source['movies']),
            'people' => PersonResource::collection($source['people']),
            'franchises' => $source['franchises'],
            'collections' => $source['collections'],
        ];
    }
}

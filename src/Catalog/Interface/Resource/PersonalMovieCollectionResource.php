<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            type: 'string',
            pattern: PublicId::SCHEMA_PATTERN
        ),
        'name' => new OA\Schema(
            type: 'string'
        ),
        'revision' => new OA\Schema(
            type: 'integer'
        ),
        'count' => new OA\Schema(
            type: 'integer'
        ),
        'posterUrl' => new OA\Schema(
            type: 'string',
            nullable: true
        ),
        'movies' => new OA\Schema(
            type: 'array',
            items: new OA\Schema(
                ref: MovieResource::class
            )
        ),
    ],
    required: [
        'publicId',
        'name',
        'revision',
        'count',
        'posterUrl',
        'movies'
    ],
    component: 'PersonalMovieCollectionResource'
)]
final class PersonalMovieCollectionResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));
        return PersonalMovieCollectionSummaryResource::from($source)
            + ['movies' => MovieResource::collection($source['movies'])];
    }
}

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
    ],
    required: ['publicId', 'name', 'revision', 'count', 'posterUrl'],
    component: 'PersonalMovieCollectionSummaryResource',
)]
final class PersonalMovieCollectionSummaryResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));
        return [
            'publicId' => $source['publicId'],
            'name' => $source['name'],
            'revision' => $source['revision'],
            'count' => $source['count'],
            'posterUrl' => $source['posterUrl'],
        ];
    }
}

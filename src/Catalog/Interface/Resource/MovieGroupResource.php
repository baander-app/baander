<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'collectionId' => new OA\Schema(type: 'integer'),
        'slug' => new OA\Schema(type: 'string'),
        'name' => new OA\Schema(type: 'string'),
        'count' => new OA\Schema(type: 'integer'),
        'posterUrl' => new OA\Schema(type: 'string', nullable: true),
    ],
    required: ['name', 'count', 'posterUrl'],
    component: 'MovieGroupResource',
)]
final class MovieGroupResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));
        $result = [
            'name' => $source['name'],
            'count' => $source['count'],
            'posterUrl' => $source['posterUrl'],
        ];
        if (isset($source['collectionId'])) {
            $result['collectionId'] = $source['collectionId'];
        }
        if (isset($source['slug'])) {
            $result['slug'] = $source['slug'];
        }

        return $result;
    }
}

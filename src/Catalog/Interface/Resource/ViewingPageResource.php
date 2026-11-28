<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'items' => new OA\Schema(type: 'array', items: new OA\Schema(ref: ViewingRowResource::class)),
        'nextOffset' => new OA\Schema(type: 'integer', nullable: true, minimum: 0),
        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
    ],
    required: ['items', 'nextOffset', 'expiresAt'],
    component: 'ViewingPageResource',
)]
final class ViewingPageResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert(is_array($source));
        $source['items'] = ViewingRowResource::collection($source['items']);
        return array_intersect_key($source, array_flip(['items', 'nextOffset', 'expiresAt']));
    }
}

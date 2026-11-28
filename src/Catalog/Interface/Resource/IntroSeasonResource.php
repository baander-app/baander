<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'episodes' => new OA\Schema(type: 'array', items: new OA\Schema(ref: IntroDecisionResource::class)),
    ],
    required: ['episodes'],
    component: 'IntroSeasonResource',
)]
final class IntroSeasonResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'episodes' => $source['episodes'],
        ];
    }
}

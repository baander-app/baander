<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'queued' => new OA\Schema(type: 'boolean'),
    ],
    required: ['queued'],
    component: 'IntroQueuedResource',
)]
final class IntroQueuedResource extends AbstractResource
{
    /** @return array<string, mixed> */
    public static function from(mixed $source): array
    {
        assert(is_array($source));

        return [
            'queued' => $source['queued'],
        ];
    }
}

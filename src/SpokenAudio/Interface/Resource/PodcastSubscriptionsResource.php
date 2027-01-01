<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\Subscriptions;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'The podcasts that the member subscribed to, and where another one can go',
    type: 'object',
    properties: [
        'maySubscribe' => new OA\Schema(type: 'boolean', description: 'False for a guest, and when an administrator took the right away'),
        'libraries' => new OA\Schema(
            type: 'array',
            description: 'The libraries that take podcasts from feeds and that the member can open',
            items: new OA\Schema(
                type: 'object',
                properties: ['publicId' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN), 'name' => new OA\Schema(type: 'string')],
                required: ['publicId', 'name'],
            ),
        ),
        'subscriptions' => new OA\Schema(type: 'array', items: new OA\Schema(ref: PodcastSubscriptionResource::class)),
    ],
    required: ['maySubscribe', 'libraries', 'subscriptions'],
    component: 'PodcastSubscriptionsResource',
)]
final class PodcastSubscriptionsResource extends AbstractResource
{
    /**
     * @param Subscriptions $source
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source): array
    {
        return [
            'maySubscribe' => $source->maySubscribe,
            'libraries' => array_map(
                static fn (string $id, string $name): array => ['publicId' => $id, 'name' => $name],
                array_map(strval(...), array_keys($source->libraries)),
                array_values($source->libraries),
            ),
            'subscriptions' => array_map(PodcastSubscriptionResource::from(...), $source->subscriptions),
        ];
    }
}

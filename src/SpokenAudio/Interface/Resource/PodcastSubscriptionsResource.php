<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\RefusedPodcast;
use App\SpokenAudio\Application\Query\Subscriptions;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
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
        'list' => new OA\Schema(
            type: 'object',
            description: 'What is left of the lists that the member brought from other apps',
            properties: [
                'waiting' => new OA\Schema(type: 'integer', description: 'The podcasts that the server has still to subscribe to'),
                'refused' => new OA\Schema(
                    type: 'array',
                    description: 'Those that could not be added, until the member removes them',
                    items: new OA\Schema(
                        type: 'object',
                        properties: [
                            'name' => new OA\Schema(type: 'string'),
                            'address' => new OA\Schema(type: 'string', nullable: true, description: 'Null for one that the server does not ask, which can hold a password'),
                            'message' => new OA\Schema(type: 'string', description: 'Why, in the language of the member'),
                        ],
                        required: ['name', 'address', 'message'],
                    ),
                ),
            ],
            required: ['waiting', 'refused'],
        ),
    ],
    required: ['maySubscribe', 'libraries', 'subscriptions', 'list'],
    component: 'PodcastSubscriptionsResource',
)]
final class PodcastSubscriptionsResource extends AbstractResource
{
    /**
     * @param Subscriptions $source
     * @param ?\Closure(FeedRefusal|SubscriptionRefusal): string $explain says why a podcast of a list could not be added
     *
     * @return array<string, mixed>
     */
    public static function from(mixed $source, ?\Closure $explain = null): array
    {
        return [
            'maySubscribe' => $source->maySubscribe,
            'libraries' => array_map(
                static fn (string $id, string $name): array => ['publicId' => $id, 'name' => $name],
                array_map(strval(...), array_keys($source->libraries)),
                array_values($source->libraries),
            ),
            'subscriptions' => array_map(PodcastSubscriptionResource::from(...), $source->subscriptions),
            'list' => [
                'waiting' => $source->waiting,
                'refused' => array_map(
                    static fn (RefusedPodcast $podcast): array => [
                        'name' => $podcast->name,
                        'address' => $podcast->address,
                        'message' => $explain === null ? $podcast->reason->value : $explain($podcast->reason),
                    ],
                    $source->refused,
                ),
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use App\SpokenAudio\Application\Query\Subscription;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'The feed of a show, for the one who subscribed and for administrators',
    type: 'object',
    properties: [
        'show' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'Public ID of the show'),
        'title' => new OA\Schema(type: 'string'),
        'library' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN, description: 'Public ID of the library'),
        'address' => new OA\Schema(type: 'string', description: 'It can hold the key of a subscriber'),
        'readAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'When it answered last'),
        'nextReadAt' => new OA\Schema(type: 'string', format: 'date-time', nullable: true, description: 'Null for a feed that is asked no more'),
        'failingSince' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
        'failure' => new OA\Schema(type: 'string', nullable: true, enum: [FeedRefusal::class]),
    ],
    required: ['show', 'title', 'library', 'address', 'readAt', 'nextReadAt', 'failingSince', 'failure'],
    component: 'PodcastSubscriptionResource',
)]
final class PodcastSubscriptionResource extends AbstractResource
{
    /**
     * @param Subscription $source
     *
     * @return array<string, ?string>
     */
    public static function from(mixed $source): array
    {
        return [
            'show' => $source->showPublicId,
            'title' => $source->title,
            'library' => $source->libraryPublicId,
            'address' => $source->address,
            'readAt' => $source->readAt?->format(DATE_ATOM),
            'nextReadAt' => $source->nextReadAt?->format(DATE_ATOM),
            'failingSince' => $source->failingSince?->format(DATE_ATOM),
            'failure' => $source->failure?->value,
        ];
    }
}

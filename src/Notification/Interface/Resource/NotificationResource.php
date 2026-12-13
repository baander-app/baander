<?php

declare(strict_types=1);

namespace App\Notification\Interface\Resource;

use App\Notification\Domain\Model\Notification;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public notification identifier (Nanoid)',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'category' => new OA\Schema(description: 'Notification category', type: 'string'),
        'eventType' => new OA\Schema(description: 'Event type', type: 'string'),
        'title' => new OA\Schema(description: 'Notification title', type: 'string'),
        'body' => new OA\Schema(description: 'Notification body', type: 'string'),
        'parameters' => new OA\Schema(
            description: 'Notification parameters',
            type: 'object',
            nullable: true,
        ),
        'party' => new OA\Schema(
            description: 'Public ID of the party a Party notification invites to; null for every other notification and for a Party notification stored without one',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'isRead' => new OA\Schema(description: 'Whether the notification has been read', type: 'boolean'),
        'createdAt' => new OA\Schema(
            description: 'Creation timestamp',
            type: 'string',
            format: 'date-time',
        ),
    ],
    required: ['publicId', 'category', 'eventType', 'title', 'body', 'parameters', 'party', 'isRead', 'createdAt'],
    component: 'NotificationResource',
)]
final class NotificationResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof Notification);

        return [
            'publicId' => $source->getPublicId()->toString(),
            'category' => $source->getCategory()->value,
            'eventType' => $source->getEventType(),
            'title' => $source->getTitle(),
            'body' => $source->getBody(),
            'parameters' => $source->getParameters(),
            'party' => self::party($source),
            'isRead' => $source->isRead(),
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * The party's public ID from a Party notification's reference data. The rest of the reference
     * data can hold internal IDs, so it stays out of the resource.
     */
    private static function party(Notification $notification): ?string
    {
        if ($notification->getCategory() !== NotificationCategory::Party) {
            return null;
        }
        $party = $notification->getReferenceData()['party_id'] ?? null;

        return is_string($party) ? $party : null;
    }
}

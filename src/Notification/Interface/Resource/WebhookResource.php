<?php

declare(strict_types=1);

namespace App\Notification\Interface\Resource;

use App\Notification\Application\DTO\IssuedWebhookSecret;
use App\Notification\Application\DTO\WebhookView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

/**
 * A webhook as the webhook API and the app:webhook:* commands print it. Only the payloads of
 * creation and rotation carry the plain secret, because only those use cases issue one.
 */
#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'url' => new OA\Schema(type: 'string'),
        'category_filter' => new OA\Schema(
            description: 'The notification categories delivered; null delivers every category',
            type: 'array',
            nullable: true,
            items: new OA\Schema(type: 'string'),
        ),
        'created_at' => new OA\Schema(type: 'string', format: 'date-time'),
        'updated_at' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'url', 'category_filter', 'created_at', 'updated_at'],
)]
final class WebhookResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof WebhookView);

        return [
            'publicId' => $source->publicId->toString(),
            'url' => $source->url,
            'category_filter' => $source->categoryFilter,
            'created_at' => $source->createdAt->format(\DateTimeInterface::ATOM),
            'updated_at' => $source->updatedAt->format(\DateTimeInterface::ATOM),
        ];
    }

    /** @return array<string, mixed> the created webhook with its secret and signing version */
    public static function created(IssuedWebhookSecret $issued): array
    {
        $webhook = self::from($issued->webhook);

        return [
            'publicId' => $webhook['publicId'],
            'url' => $webhook['url'],
            'category_filter' => $webhook['category_filter'],
            'secret' => $issued->secret,
            'signing_version' => $issued->webhook->signingVersion,
            'created_at' => $webhook['created_at'],
            'updated_at' => $webhook['updated_at'],
        ];
    }

    /** @return array{publicId: string, secret: string, signing_version: int} */
    public static function rotated(IssuedWebhookSecret $issued): array
    {
        return [
            'publicId' => $issued->webhook->publicId->toString(),
            'secret' => $issued->secret,
            'signing_version' => $issued->webhook->signingVersion,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyRecap;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What an ended party played and skipped, with who added each item',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Party session public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'kind' => new OA\Schema(description: 'Only a jam\'s recap saves as a playlist', type: 'string', enum: ['watch_party', 'jam']),
        'endedAt' => new OA\Schema(
            description: 'When the party ended; the recap is readable for 30 days after it, or while the party\'s room exists',
            type: 'string',
            format: 'date-time',
        ),
        'items' => new OA\Schema(
            description: 'The items the party played or skipped, in queue order. The item the party stood on when it ended and those still waiting are not part of it',
            type: 'array',
            items: new OA\Schema(
                type: 'object',
                properties: [
                    'publicId' => new OA\Schema(
                        type: 'string',
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'mediaKind' => new OA\Schema(type: 'string', enum: ['video', 'song']),
                    'mediaId' => new OA\Schema(
                        description: 'Public ID of the video or song; null once the media is gone, which makes the item unavailable',
                        type: 'string',
                        nullable: true,
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'state' => new OA\Schema(type: 'string', enum: ['played', 'skipped']),
                    'title' => new OA\Schema(description: 'The title the item had when it was added', type: 'string'),
                    'subtitle' => new OA\Schema(description: 'The song\'s artist, or the series an episode belongs to, when it was added', type: 'string', nullable: true),
                    'addedBy' => new OA\Schema(
                        description: 'Public ID of the member who added the item; null once their account is gone, when clients show them as a former member',
                        type: 'string',
                        nullable: true,
                        minLength: PublicId::LENGTH,
                        maxLength: PublicId::LENGTH,
                        pattern: PublicId::SCHEMA_PATTERN,
                    ),
                    'addedByName' => new OA\Schema(description: 'The name of the member who added the item, when they added it', type: 'string', nullable: true),
                ],
                required: ['publicId', 'mediaKind', 'mediaId', 'state', 'title', 'subtitle', 'addedBy', 'addedByName'],
            ),
        ),
    ],
    required: ['publicId', 'kind', 'endedAt', 'items'],
    component: 'PartyRecapResource',
)]
final class PartyRecapResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyRecap);

        return [
            'publicId' => $source->publicId->toString(),
            'kind' => $source->kind->value,
            'endedAt' => PartySessionResource::instant($source->endedAt),
            'items' => array_map(PartySessionResource::queueItem(...), $source->items),
        ];
    }
}

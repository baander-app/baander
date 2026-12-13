<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyRoomPreview;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'What a party room\'s link shows a signed-in user: the room, its owner, and the party running in it as that party\'s own link shows it to the user',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Party room public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(type: 'string'),
        'ownerName' => new OA\Schema(description: 'The owner\'s display name', type: 'string'),
        'status' => new OA\Schema(
            description: 'Whether a party runs in the room; a waiting room has no party to join or ask to join',
            type: 'string',
            enum: ['waiting', 'running'],
        ),
        'party' => new OA\Schema(
            description: 'The running party\'s preview; null while the room waits',
            ref: PartyLinkPreviewResource::class,
            nullable: true,
        ),
    ],
    required: ['publicId', 'name', 'ownerName', 'status', 'party'],
    component: 'PartyRoomPreviewResource',
)]
final class PartyRoomPreviewResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyRoomPreview);

        return [
            'publicId' => $source->publicId->toString(),
            'name' => $source->name,
            'ownerName' => $source->ownerName,
            'status' => $source->party === null ? 'waiting' : 'running',
            'party' => $source->party === null ? null : PartyLinkPreviewResource::from($source->party),
        ];
    }
}

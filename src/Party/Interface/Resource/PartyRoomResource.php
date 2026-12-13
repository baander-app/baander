<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyRoomView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A party room: a named room with a permanent link, in which its owner starts parties one after another',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Party room public ID; its link opens `GET /api/party/rooms/{publicId}/preview`',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(type: 'string', minLength: 1, maxLength: 100),
        'ownerUserId' => new OA\Schema(
            description: 'The owner\'s user public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'ownerName' => new OA\Schema(description: 'The owner\'s display name', type: 'string'),
        'runningPartyId' => new OA\Schema(
            description: 'Public ID of the party running in the room; null while the room waits for the next one',
            type: 'string',
            nullable: true,
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'createdAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'updatedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['publicId', 'name', 'ownerUserId', 'ownerName', 'runningPartyId', 'createdAt', 'updatedAt'],
    component: 'PartyRoomResource',
)]
final class PartyRoomResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyRoomView);

        return [
            'publicId' => $source->publicId->toString(),
            'name' => $source->name,
            'ownerUserId' => $source->ownerUserId->toString(),
            'ownerName' => $source->ownerName,
            'runningPartyId' => $source->runningPartyId?->toString(),
            'createdAt' => $source->createdAt->format(\DateTimeInterface::ATOM),
            'updatedAt' => $source->updatedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}

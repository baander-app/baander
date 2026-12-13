<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyRoomMemberView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'A person a party room remembers: they held an invitation to one of its parties, and join its later parties without one',
    type: 'object',
    properties: [
        'userId' => new OA\Schema(
            description: 'User public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'displayName' => new OA\Schema(type: 'string'),
        'rememberedAt' => new OA\Schema(description: 'When an invitation to one of the room\'s parties first put them on the list', type: 'string', format: 'date-time'),
    ],
    required: ['userId', 'displayName', 'rememberedAt'],
    component: 'PartyRoomMemberResource',
)]
final class PartyRoomMemberResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyRoomMemberView);

        return [
            'userId' => $source->userId->toString(),
            'displayName' => $source->displayName,
            'rememberedAt' => $source->rememberedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyPendingInvitationView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'partyId' => new OA\Schema(
            description: 'Party session public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'kind' => new OA\Schema(type: 'string', enum: ['watch_party', 'jam']),
        'hostDisplayName' => new OA\Schema(
            description: 'The host\'s display name; null while the party has no host',
            type: 'string',
            nullable: true,
        ),
        'invitedAt' => new OA\Schema(type: 'string', format: 'date-time'),
    ],
    required: ['partyId', 'kind', 'hostDisplayName', 'invitedAt'],
    component: 'PartyPendingInvitationResource',
)]
final class PartyPendingInvitationResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyPendingInvitationView);

        return [
            'partyId' => $source->sessionId->toString(),
            'kind' => $source->kind->value,
            'hostDisplayName' => $source->hostName,
            'invitedAt' => $source->invitedAt->format(\DateTimeInterface::ATOM),
        ];
    }
}

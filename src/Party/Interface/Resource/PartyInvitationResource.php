<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyInvitationView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'userId' => new OA\Schema(
            description: 'Invited user public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'displayName' => new OA\Schema(description: 'The invited user\'s name', type: 'string'),
        'invitedAt' => new OA\Schema(
            description: 'Invitation timestamp',
            type: 'string',
            format: 'date-time',
        ),
        'declinedAt' => new OA\Schema(
            description: 'When the user declined the invitation; null for one they have not declined, or joined with since',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
        'inParty' => new OA\Schema(
            description: 'Whether the user takes live part in the party',
            type: 'boolean',
        ),
    ],
    required: ['userId', 'displayName', 'invitedAt', 'declinedAt', 'inParty'],
    component: 'PartyInvitationResource',
)]
final class PartyInvitationResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyInvitationView);

        return [
            'userId' => $source->userId->toString(),
            'displayName' => $source->displayName,
            'invitedAt' => $source->invitedAt->format(\DateTimeInterface::ATOM),
            'declinedAt' => $source->declinedAt?->format(\DateTimeInterface::ATOM),
            'inParty' => $source->inParty,
        ];
    }
}

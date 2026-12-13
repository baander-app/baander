<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyRoomPastParty;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'An ended party of a party room whose recap the caller reads at `GET /api/party/sessions/{publicId}/recap`',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Party session public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'kind' => new OA\Schema(type: 'string', enum: ['watch_party', 'jam']),
        'startedAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'endedAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'endedByAdministrator' => new OA\Schema(description: 'Whether a super admin ended the party', type: 'boolean'),
    ],
    required: ['publicId', 'kind', 'startedAt', 'endedAt', 'endedByAdministrator'],
    component: 'PartyRoomPastPartyResource',
)]
final class PartyRoomPastPartyResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyRoomPastParty);

        return [
            'publicId' => $source->publicId->toString(),
            'kind' => $source->kind->value,
            'startedAt' => $source->startedAt->format(\DateTimeInterface::ATOM),
            'endedAt' => $source->endedAt->format(\DateTimeInterface::ATOM),
            'endedByAdministrator' => $source->endedByAdministrator,
        ];
    }
}

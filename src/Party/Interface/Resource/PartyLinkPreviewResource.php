<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyLinkPreview;
use App\Party\Application\DTO\PartyViewerStatus;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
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
        'hostDisplayName' => new OA\Schema(
            description: 'The host\'s display name; null while the party has no host',
            type: 'string',
            nullable: true,
        ),
        'status' => new OA\Schema(
            description: 'Where the caller stands: a live member, invited (they join from the link), free to ask the host, waiting for the host\'s answer, kept out by a decline or a removal, or the party has ended',
            type: 'string',
            enum: ['member', 'invited', 'can_ask', 'requested', 'barred', 'ended'],
        ),
        'barSource' => new OA\Schema(
            description: 'Who keeps a barred caller out: the host declined their request or removed them, or an administrator removed them; null unless the status is `barred`',
            type: 'string',
            enum: ['declined_by_host', 'removed_by_host', 'removed_by_administrator'],
            nullable: true,
        ),
        'invitation' => new OA\Schema(
            description: 'Whether an invited caller declined their invitation: they may still join, and joining takes the decline back. Null for a caller the party\'s room remembers who holds no invitation, and unless the status is `invited`',
            type: 'string',
            enum: [InvitationStanding::Open->value, InvitationStanding::Declined->value],
            nullable: true,
        ),
        'recap' => new OA\Schema(
            description: 'Whether the caller may read the ended party\'s recap: they took part, were not removed, and the party ended within the last 30 days or belongs to a party room',
            type: 'boolean',
        ),
        'endedByAdministrator' => new OA\Schema(
            description: 'Whether an administrator ended the party; false unless the status is `ended`. It never says which administrator',
            type: 'boolean',
        ),
        'requestExpiresAt' => new OA\Schema(
            description: 'When the caller\'s pending request to join lapses; null unless the status is `requested`',
            type: 'string',
            format: 'date-time',
            nullable: true,
        ),
    ],
    required: ['publicId', 'kind', 'hostDisplayName', 'status', 'barSource', 'invitation', 'recap', 'endedByAdministrator', 'requestExpiresAt'],
    component: 'PartyLinkPreviewResource',
)]
final class PartyLinkPreviewResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyLinkPreview);

        return [
            'publicId' => $source->sessionId->toString(),
            'kind' => $source->kind->value,
            'hostDisplayName' => $source->hostName,
            'status' => $source->status->value,
            'barSource' => $source->barSource?->value,
            'invitation' => $source->invitation?->value,
            'recap' => $source->recap,
            'endedByAdministrator' => $source->endedByAdministrator,
            'requestExpiresAt' => $source->requestLapsesAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}

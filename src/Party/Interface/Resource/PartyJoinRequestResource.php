<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyJoinRequestView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'userId' => new OA\Schema(
            description: 'The requester\'s user public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'displayName' => new OA\Schema(description: 'The requester\'s display name', type: 'string'),
        'requestedAt' => new OA\Schema(type: 'string', format: 'date-time'),
        'expiresAt' => new OA\Schema(description: 'When the request lapses, 15 minutes after it was made', type: 'string', format: 'date-time'),
    ],
    required: ['userId', 'displayName', 'requestedAt', 'expiresAt'],
    component: 'PartyJoinRequestResource',
)]
final class PartyJoinRequestResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyJoinRequestView);

        return [
            'userId' => $source->userId->toString(),
            'displayName' => $source->displayName,
            'requestedAt' => $source->requestedAt->format(\DateTimeInterface::ATOM),
            'expiresAt' => $source->lapsesAt->format(\DateTimeInterface::ATOM),
        ];
    }
}

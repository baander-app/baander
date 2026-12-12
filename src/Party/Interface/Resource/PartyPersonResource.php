<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyPersonView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'userId' => new OA\Schema(
            description: 'User public ID, to invite them by',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'displayName' => new OA\Schema(type: 'string'),
    ],
    required: ['userId', 'displayName'],
    component: 'PartyPersonResource',
)]
final class PartyPersonResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyPersonView);

        return [
            'userId' => $source->userId->toString(),
            'displayName' => $source->displayName,
        ];
    }
}

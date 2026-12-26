<?php

declare(strict_types=1);

namespace App\Auth\Interface\Resource;

use App\Auth\Application\DTO\RecordedAccount;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(description: 'The display name as it is now', type: 'string'),
    ],
    required: ['publicId', 'name'],
    component: 'RecordedAccountResource',
)]
final class RecordedAccountResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof RecordedAccount);

        return [
            'publicId' => $source->publicId->toString(),
            'name' => $source->name,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Playlist\Interface\Resource;

use App\Playlist\Domain\ReadModel\PlaylistCollaborator;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: "The collaborator's public id",
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(description: "The name of the collaborator's account", type: 'string'),
    ],
    required: ['publicId', 'name'],
    component: 'PlaylistCollaboratorResource',
)]
final class PlaylistCollaboratorResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PlaylistCollaborator);

        return [
            'publicId' => $source->publicId->toString(),
            'name' => $source->name,
        ];
    }
}

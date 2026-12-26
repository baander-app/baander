<?php

declare(strict_types=1);

namespace App\Playlist\Interface\Resource;

use App\Playlist\Domain\ReadModel\PlaylistCollaborator;
use App\Playlist\Domain\ReadModel\PlaylistCover;
use App\Playlist\Domain\ReadModel\PlaylistReadView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'ownerPublicId' => new OA\Schema(
            description: "The owner's public id",
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'collaboratorPublicIds' => new OA\Schema(
            description: 'The public ids of the collaborators, oldest first',
            type: 'array',
            items: new OA\Schema(
                type: 'string',
                minLength: PublicId::LENGTH,
                maxLength: PublicId::LENGTH,
                pattern: PublicId::SCHEMA_PATTERN,
            ),
        ),
        'collaborators' => new OA\Schema(
            description: 'The collaborators in the same order, with the names of their accounts',
            type: 'array',
            items: new OA\Schema(ref: PlaylistCollaboratorResource::class),
        ),
        'name' => new OA\Schema(description: 'Playlist name', type: 'string'),
        'description' => new OA\Schema(
            description: 'Playlist description',
            type: 'string',
            nullable: true,
        ),
        'isPublic' => new OA\Schema(description: 'Whether the playlist is public', type: 'boolean'),
        'isCollaborative' => new OA\Schema(description: 'Whether collaborators may change the songs', type: 'boolean'),
        'isSmart' => new OA\Schema(description: 'Whether the playlist is auto-generated', type: 'boolean'),
        'songCount' => new OA\Schema(description: 'Number of songs the viewer can see', type: 'integer'),
        'coverImages' => new OA\Schema(
            description: 'The covers of the first different albums among the songs the viewer can see, in the order of the songs',
            type: 'array',
            items: new OA\Schema(ref: PlaylistCoverResource::class),
            maxItems: 4,
        ),
        'createdAt' => new OA\Schema(
            description: 'Creation timestamp',
            type: 'string',
            format: 'date-time',
        ),
    ],
    required: [
        'publicId',
        'ownerPublicId',
        'collaboratorPublicIds',
        'collaborators',
        'name',
        'isPublic',
        'isCollaborative',
        'isSmart',
        'songCount',
        'coverImages',
        'createdAt',
    ],
    component: 'PlaylistResource',
)]
final class PlaylistResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PlaylistReadView);

        return self::at('', $source);
    }

    /**
     * @param list<PlaylistReadView> $sources
     *
     * @return list<array<string, mixed>>
     */
    public static function allAt(string $baseUrl, array $sources): array
    {
        return array_map(static fn (PlaylistReadView $source): array => self::at($baseUrl, $source), $sources);
    }

    /**
     * With the addresses of the covers at this origin.
     *
     * @return array<string, mixed>
     */
    public static function at(string $baseUrl, PlaylistReadView $source): array
    {
        return [
            'publicId' => $source->getPublicId()->toString(),
            'ownerPublicId' => $source->getOwnerPublicId()->toString(),
            'collaboratorPublicIds' => array_map(
                static fn (PlaylistCollaborator $collaborator): string => $collaborator->publicId->toString(),
                $source->getCollaborators(),
            ),
            'collaborators' => PlaylistCollaboratorResource::collection($source->getCollaborators()),
            'name' => $source->getName(),
            'description' => $source->getDescription(),
            'isPublic' => $source->isPublic(),
            'isCollaborative' => $source->isCollaborative(),
            'isSmart' => $source->isSmart(),
            'songCount' => $source->getSongCount(),
            'coverImages' => array_map(
                static fn (PlaylistCover $cover): array => PlaylistCoverResource::at($baseUrl, $cover),
                $source->getCovers(),
            ),
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Party\Interface\Resource;

use App\Party\Application\DTO\PartyRecapPlaylist;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    description: 'The playlist a jam\'s recap was saved as, and which of the recap\'s items it took',
    type: 'object',
    properties: [
        'playlistId' => new OA\Schema(
            description: 'The new playlist\'s public ID',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'saved' => new OA\Schema(
            description: 'Public IDs of the recap items whose songs the playlist holds, in recap order. A song the recap lists twice is in the playlist once',
            type: 'array',
            items: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        ),
        'unavailable' => new OA\Schema(
            description: 'Public IDs of the recap items the playlist left out, in recap order: songs the caller cannot see in their own libraries, and songs that are gone',
            type: 'array',
            items: new OA\Schema(type: 'string', minLength: PublicId::LENGTH, maxLength: PublicId::LENGTH, pattern: PublicId::SCHEMA_PATTERN),
        ),
    ],
    required: ['playlistId', 'saved', 'unavailable'],
    component: 'PartyRecapPlaylistResource',
)]
final class PartyRecapPlaylistResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof PartyRecapPlaylist);

        return [
            'playlistId' => $source->playlistId->toString(),
            'saved' => array_map(static fn (PublicId $item): string => $item->toString(), $source->saved),
            'unavailable' => array_map(static fn (PublicId $item): string => $item->toString(), $source->unavailable),
        ];
    }
}

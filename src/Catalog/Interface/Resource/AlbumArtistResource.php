<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Shared\Domain\Model\PublicId;
use OpenApi\Spec as OA;

/** An artist credited on an album, as the answers about albums list them. */
#[OA\Schema(
    description: 'An artist credited on an album',
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'name' => new OA\Schema(description: 'The name the album credits the artist under', type: 'string'),
        'role' => new OA\Schema(type: 'string', nullable: true),
    ],
    required: ['publicId', 'name', 'role'],
    component: 'AlbumArtistResource',
)]
final class AlbumArtistResource
{
}

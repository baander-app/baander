<?php

declare(strict_types=1);

namespace App\Playlist\Interface\Resource;

use App\Playlist\Domain\ReadModel\PlaylistCover;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'url' => new OA\Schema(
            description: 'Address of the image file. An app needs the `library` scope to load it, not only `playlist`',
            type: 'string',
        ),
        'blurhash' => new OA\Schema(description: 'Placeholder for the time until the image is loaded', type: 'string', nullable: true),
    ],
    required: ['url', 'blurhash'],
    component: 'PlaylistCoverResource',
)]
final class PlaylistCoverResource extends AbstractResource
{
    /** @return array{url: string, blurhash: string|null} */
    public static function from(mixed $source): array
    {
        assert($source instanceof PlaylistCover);

        return self::at('', $source);
    }

    /** @return array{url: string, blurhash: string|null} */
    public static function at(string $baseUrl, PlaylistCover $cover): array
    {
        return [
            'url' => $baseUrl . '/api/images/' . $cover->imagePublicId . '/file',
            'blurhash' => $cover->blurhash,
        ];
    }
}

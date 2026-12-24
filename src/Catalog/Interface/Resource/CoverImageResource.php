<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Catalog\Application\Command\Cover\CoverImageView;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

/**
 * The `data` of a cover upload response, and of `app:album:cover:set --json` and `app:artist:cover:set --json`.
 */
#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
        'url' => new OA\Schema(type: 'string'),
        'size' => new OA\Schema(description: 'Size of the stored file in bytes', type: 'integer'),
        'width' => new OA\Schema(type: 'integer'),
        'height' => new OA\Schema(type: 'integer'),
    ],
    required: ['publicId', 'url', 'size', 'width', 'height'],
    component: 'CoverImageResource',
)]
final class CoverImageResource extends AbstractResource
{
    /**
     * @return array{publicId: string, url: string, size: int, width: int, height: int}
     */
    public static function from(mixed $source): array
    {
        assert($source instanceof CoverImageView);

        return [
            'publicId' => $source->publicId,
            'url' => '/api/images/' . $source->publicId . '/file',
            'size' => $source->size,
            'width' => $source->width,
            'height' => $source->height,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Catalog\Domain\Model\Album;

/**
 * An album as an album list shows it: with its cover image's public ID and blurhash, null when it
 * has no cover, and the artists credited on it.
 */
final readonly class AlbumListEntry
{
    /**
     * @param array<int, array{publicId: string, name: string, role: string|null}> $artists
     */
    public function __construct(
        public Album $album,
        public ?string $coverPublicId,
        public ?string $coverBlurhash,
        public array $artists,
    ) {}
}

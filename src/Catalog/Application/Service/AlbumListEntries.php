<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Dto\AlbumListEntry;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Media\Application\Port\ImagePortInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * Reads what an album list shows of each album beside its own fields: its cover and its credits,
 * each in one lookup for the page.
 */
final readonly class AlbumListEntries
{
    public function __construct(
        private AlbumPortInterface $albums,
        private ImagePortInterface $images,
    ) {}

    /**
     * @param list<Album> $albums albums the reader can see
     *
     * @return list<AlbumListEntry>
     */
    public function forAlbums(array $albums): array
    {
        $coverIds = array_map(static fn (Album $album): ?Uuid => $album->getCoverImageId(), $albums)
            |> array_filter(...)
            |> array_values(...);
        $covers = $coverIds === [] ? [] : $this->images->findByUuids($coverIds);
        $artists = $this->albums->getArtistNamesForAlbums(array_map(static fn (Album $album): Uuid => $album->getId(), $albums));

        return array_map(
            static function (Album $album) use ($covers, $artists): AlbumListEntry {
                $cover = $covers[$album->getCoverImageId()?->toString() ?? ''] ?? null;

                return new AlbumListEntry(
                    $album,
                    $cover?->getPublicId()->toString(),
                    $cover?->getBlurhash(),
                    $artists[$album->getId()->toString()] ?? [],
                );
            },
            $albums,
        );
    }
}

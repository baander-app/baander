<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Resource;

use App\Catalog\Application\Dto\AlbumListEntry;
use App\Catalog\Domain\Model\Album;
use App\Media\Domain\Model\Image;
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
        'title' => new OA\Schema(description: 'Album title', type: 'string'),
        'type' => new OA\Schema(description: 'Album type', type: 'string'),
        'year' => new OA\Schema(
            description: 'Release year',
            type: 'integer',
            nullable: true,
        ),
        'label' => new OA\Schema(
            description: 'Record label',
            type: 'string',
            nullable: true,
        ),
        'barcode' => new OA\Schema(
            description: 'Barcode',
            type: 'string',
            nullable: true,
        ),
        'country' => new OA\Schema(
            description: 'Country of release',
            type: 'string',
            nullable: true,
        ),
        'language' => new OA\Schema(
            description: 'Release language as stored; usually a language code, but tag readers may store free text',
            type: 'string',
            nullable: true,
        ),
        'mbid' => new OA\Schema(
            description: 'MusicBrainz release group ID',
            type: 'string',
            nullable: true,
        ),
        'releaseMbid' => new OA\Schema(
            description: 'MusicBrainz release (edition) the album was matched to; null until a match is applied',
            type: 'string',
            nullable: true,
        ),
        'artists' => new OA\Schema(
            description: 'The artists credited on the album, the first one as its main artist. An answer about the album itself without its credits leaves them out.',
            type: 'array',
            items: new OA\Schema(ref: AlbumArtistResource::class),
        ),
        'lockedFields' => new OA\Schema(
            description: 'Fields locked from automatic updates',
            type: 'array',
            items: new OA\Schema(type: 'string'),
        ),
        'createdAt' => new OA\Schema(
            description: 'Creation timestamp',
            type: 'string',
            format: 'date-time',
        ),
    ],
    required: ['publicId', 'title', 'type', 'lockedFields', 'createdAt'],
    component: 'AlbumResource',
)]
final class AlbumResource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof Album);

        return [
            'publicId' => $source->getPublicId()->toString(),
            'title' => $source->getTitle(),
            'type' => $source->getType(),
            'year' => $source->getYear(),
            'label' => $source->getLabel(),
            'barcode' => $source->getBarcode(),
            'country' => $source->getCountry(),
            'language' => $source->getLanguage(),
            'mbid' => $source->getMbid(),
            'releaseMbid' => $source->getReleaseMbid(),
            'lockedFields' => $source->getLockedFields(),
            'createdAt' => $source->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * @param array<int, array{publicId: string, name: string, role: string|null}> $artists
     * @return array<string, mixed>
     */
    public static function fromWithCoverAndArtists(Album $album, ?Image $coverImage, array $artists, string $baseUrl = ''): array
    {
        $data = self::from($album);
        $data['coverImage'] = self::cover($coverImage?->getPublicId()->toString(), $coverImage?->getBlurhash(), $baseUrl);
        $data['artists'] = $artists;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromListEntry(AlbumListEntry $entry, string $baseUrl = ''): array
    {
        $data = self::from($entry->album);
        $data['coverImage'] = self::cover($entry->coverPublicId, $entry->coverBlurhash, $baseUrl);
        $data['artists'] = $entry->artists;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function fromWithCover(Album $album, ?Image $coverImage, string $baseUrl = ''): array
    {
        return self::fromWithCoverAndArtists($album, $coverImage, [], $baseUrl);
    }

    /** @return array{url: string, blurhash: string|null}|null */
    private static function cover(?string $publicId, ?string $blurhash, string $baseUrl): ?array
    {
        return $publicId === null ? null : ['url' => $baseUrl . '/api/images/' . $publicId . '/file', 'blurhash' => $blurhash];
    }
}

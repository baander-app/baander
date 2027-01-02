<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

use App\Catalog\Application\Command\Cover\CoverOwner;
use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Domain\Model\Album;
use App\Catalog\Domain\Model\Artist;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;

/**
 * Finds and saves the album or artist whose cover the cover use cases change.
 */
final readonly class CoverOwners
{
    public function __construct(
        private AlbumPortInterface $albums,
        private ArtistPortInterface $artists,
    ) {
    }

    /**
     * @throws InvalidInputException when the public ID is malformed
     * @throws NotFoundException     when no album or artist has the public ID
     */
    public function find(CoverOwner $kind, string $publicId): Album|Artist
    {
        $id = CatalogInput::publicId($publicId);

        $owner = match ($kind) {
            CoverOwner::Album => $this->albums->findByPublicId($id),
            CoverOwner::Artist => $this->artists->findByPublicId($id),
        };
        if ($owner === null) {
            throw self::notFound($kind, $publicId);
        }

        return $owner;
    }

    /**
     * Locks the owner's row FOR NO KEY UPDATE inside the caller's transaction, before an image that names it is stored.
     * The image's foreign key takes FOR KEY SHARE, which passes the lock of a match that is about to merge the artist.
     * The save would then wait for the match, and the match for the image.
     *
     * @throws NotFoundException when the artist was merged or deleted meanwhile
     */
    public function lock(Album|Artist $owner): void
    {
        if ($owner instanceof Album) {
            $this->albums->lockInIdOrder([$owner->getId()]);
        } elseif (!$this->artists->lockForChange($owner->getId())) {
            throw self::notFound(CoverOwner::Artist, $owner->getPublicId()->toString());
        }
    }

    public function save(Album|Artist $owner): void
    {
        if ($owner instanceof Album) {
            $this->albums->save($owner);

            return;
        }

        $this->artists->save($owner);
    }

    private static function notFound(CoverOwner $kind, string $publicId): NotFoundException
    {
        return new NotFoundException(sprintf('%s "%s" not found.', $kind->label(), $publicId));
    }
}

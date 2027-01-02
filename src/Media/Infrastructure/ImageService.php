<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Service\ImageDelivery;
use App\Media\Domain\Model\Image;
use App\Media\Domain\ReadModel\ImageReadView;
use App\Media\Domain\Repository\ImageRepositoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\MediaReadScope;

final class ImageService implements ImagePortInterface
{
    public function __construct(
        private readonly ImageRepositoryInterface $imageRepository,
        private readonly ?ImageDelivery $delivery = null,
    ) {
    }

    public function findVisibleByPublicId(PublicId $publicId, MediaReadScope $scope): ?ImageReadView
    {
        return $this->imageRepository->findVisibleByPublicId($publicId, $scope);
    }

    public function deliveryFile(Image|ImageReadView $image, ?string $preset = null): ?array
    {
        return ($this->delivery ?? throw new \LogicException('Image delivery is unavailable.'))
            ->resolve($image, $preset);
    }

    public function saveVisibleBlurhash(Uuid $imageId, string $blurhash, MediaReadScope $scope): bool
    {
        return $this->imageRepository->saveVisibleBlurhash($imageId, $blurhash, $scope);
    }

    public function findByPublicId(PublicId $publicId): ?Image
    {
        return $this->imageRepository->findByPublicId($publicId);
    }

    public function findByUuid(Uuid $uuid): ?Image
    {
        return $this->imageRepository->findByUuid($uuid);
    }

    public function findByUuids(array $uuids): array
    {
        return $this->imageRepository->findByUuids($uuids);
    }

    /**
     * @return Image[]
     */
    public function findByOwner(string $imageableType, Uuid $ownerId): array
    {
        return $this->imageRepository->findByOwner($imageableType, $ownerId);
    }

    public function findManagedVideoArtwork(Uuid $libraryId, string $pathPrefix): array
    {
        return $this->imageRepository->findManagedVideoArtwork($libraryId, $pathPrefix);
    }

    public function findPrimaryForOwner(string $imageableType, Uuid $ownerId): ?Image
    {
        return $this->imageRepository->findPrimaryForOwner($imageableType, $ownerId);
    }

    public function save(Image $image): void
    {
        $this->imageRepository->save($image);
    }

    public function assignArtistOwner(Uuid $imageId, Uuid $artistId): bool
    {
        return $this->imageRepository->assignArtistOwner($imageId, $artistId);
    }

    public function delete(Image $image): void
    {
        $this->imageRepository->delete($image);
    }

    public function deleteByUuids(array $uuids): array
    {
        return $this->imageRepository->deleteByUuids($uuids);
    }
}

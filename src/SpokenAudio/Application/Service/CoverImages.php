<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Throwable;

/** Keeps covers as images of their library, which decides who may see them. */
final readonly class CoverImages
{
    public function __construct(
        private StoragePortInterface $storage,
        private ImagePortInterface $images,
        private LoggerInterface $logger,
    ) {}

    /**
     * Stores the file only; its row is written in the transaction that uses it.
     *
     * @param string $kind what the cover is of, `audiobook` or `podcast`
     */
    public function store(Uuid $libraryId, CoverPicture $picture, string $kind): Image
    {
        $stored = $this->storage->storeFromBytes(
            $picture->bytes,
            sprintf('images/%s/%s/%s.%s', $kind, $libraryId->toString(), Uuid::v7()->toString(), $picture->extension),
        );

        return Image::create(
            path: $stored->getPath(),
            extension: $picture->extension,
            mimeType: $picture->mediaType,
            size: $stored->getSize(),
            width: $picture->width,
            height: $picture->height,
            imageableType: $kind,
            libraryId: $libraryId,
        );
    }

    /** Removes images that nothing shows any more, after the commit. */
    public function remove(Uuid ...$imageIds): void
    {
        foreach ($imageIds as $imageId) {
            try {
                $image = $this->images->findByUuid($imageId);
                if ($image !== null) {
                    $this->images->delete($image);
                    $this->discard($image);
                }
            } catch (Throwable $failure) {
                $this->logger->error('Failed to remove a former cover.', ['image' => $imageId->toString(), 'exception' => $failure]);
            }
        }
    }

    /** Removes the file of an image whose row was not written. */
    public function discard(?Image $image): void
    {
        if ($image === null) {
            return;
        }
        try {
            $this->storage->delete($image->getPath());
        } catch (Throwable $failure) {
            $this->logger->error('Failed to remove a picture that is not used.', ['path' => $image->getPath(), 'exception' => $failure]);
        }
    }
}

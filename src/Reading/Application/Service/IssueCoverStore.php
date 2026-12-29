<?php

declare(strict_types=1);

namespace App\Reading\Application\Service;

use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Throwable;

/** Keeps the drawn covers as images of their library, which decides who may see them. */
final readonly class IssueCoverStore
{
    public function __construct(
        private StoragePortInterface $storage,
        private ImagePortInterface $images,
        private LoggerInterface $logger,
    ) {
    }

    /** Stores the file only; save() writes its row in the transaction that uses it. */
    public function prepare(Uuid $libraryId, string $jpeg): ?Image
    {
        $size = @getimagesizefromstring($jpeg);
        if ($size === false) {
            return null;
        }
        $stored = $this->storage->storeFromBytes($jpeg, sprintf('images/publication/%s/%s.jpg', $libraryId->toString(), Uuid::v7()->toString()));

        return Image::create(
            path: $stored->getPath(),
            extension: 'jpg',
            mimeType: 'image/jpeg',
            size: $stored->getSize(),
            width: $size[0],
            height: $size[1],
            imageableType: 'publication',
            libraryId: $libraryId,
        );
    }

    public function save(Image $image): void
    {
        $this->images->save($image);
    }

    /** Removes a cover that its copy gave up, after the commit. */
    public function remove(Uuid $imageId): void
    {
        try {
            $image = $this->images->findByUuid($imageId);
            if ($image !== null) {
                $this->images->delete($image);
                $this->discard($image);
            }
        } catch (Throwable $failure) {
            $this->logger->error('Failed to remove the former cover of an issue.', ['image' => $imageId->toString(), 'exception' => $failure]);
        }
    }

    /** Removes the file of a cover that no committed copy uses. */
    public function discard(Image $image): void
    {
        try {
            $this->storage->delete($image->getPath());
        } catch (Throwable $failure) {
            $this->logger->error('Failed to remove the cover of an issue that was not imported.', ['path' => $image->getPath(), 'exception' => $failure]);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Metadata\Application\CommandHandler;

use App\Catalog\Application\Port\AlbumPortInterface;
use App\Catalog\Application\Port\MetadataContentReaderPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Library\Application\Port\LibraryMediaFileResolverInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Metadata\Application\Command\ExtractAlbumCoverCommand;
use App\Shared\Domain\Model\Uuid;
use Baander\MediaMetadata\Model\CoverArt;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class ExtractAlbumCoverHandler
{
    private const MAX_COVER_SIZE = 10 * 1024 * 1024; // 10 MB

    private const array SUPPORTED_MIME_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly MetadataContentReaderPortInterface $metadataReader,
        private readonly SongPortInterface $songService,
        private readonly AlbumPortInterface $albumService,
        private readonly ImagePortInterface $imagePort,
        private readonly StoragePortInterface $storage,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly LibraryMediaFileResolverInterface $libraryFiles,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(ExtractAlbumCoverCommand $command): void
    {
        $album = $this->albumService->findByUuid($command->getAlbumId());

        if ($album === null) {
            $this->log('warning', 'Album not found for cover extraction, skipping', [
                'album_id' => $command->getAlbumId()->toString(),
            ]);

            return;
        }

        if ($album->getCoverImageId() !== null) {
            $this->log('debug', 'Album already has a cover image, skipping', [
                'album_id' => $album->getId()->toString(),
            ]);

            return;
        }

        $coverArt = $this->extractCover($album->getId(), $album->getLibraryId());

        if ($coverArt === null) {
            return;
        }

        if ($coverArt->getImageData() === '') {
            $this->log('debug', 'Cover art has no image data, skipping', [
                'album_id' => $album->getId()->toString(),
            ]);

            return;
        }

        $mimeType = $coverArt->getMimeType();
        if (!isset(self::SUPPORTED_MIME_TYPES[$mimeType])) {
            $this->log('warning', 'Cover art has unsupported MIME type, skipping', [
                'album_id' => $album->getId()->toString(),
                'mime_type' => $mimeType,
            ]);

            return;
        }

        if ($coverArt->getImageSize() > self::MAX_COVER_SIZE) {
            $this->log('warning', 'Cover art exceeds maximum size, skipping', [
                'album_id' => $album->getId()->toString(),
                'size' => $coverArt->getImageSize(),
                'max_size' => self::MAX_COVER_SIZE,
            ]);

            return;
        }

        $extension = self::SUPPORTED_MIME_TYPES[$mimeType];
        // Cleanup must never remove the file produced by another delivery.
        $relativePath = 'images/album/' . $album->getId()->toString() . '/' . Uuid::generate()->toString() . '.' . $extension;

        try {
            $storedFile = $this->storage->storeFromBytes($coverArt->getImageData(), $relativePath);
        } catch (\Throwable $e) {
            $this->log('error', 'Failed to store cover art file', [
                'album_id' => $album->getId()->toString(),
                'path' => $relativePath,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $transactionStarted = false;
        $commitAttempted = false;
        try {
            $image = Image::create(
                path: $storedFile->getPath(),
                extension: $extension,
                mimeType: $mimeType,
                size: $coverArt->getImageSize(),
                width: $coverArt->getWidth(),
                height: $coverArt->getHeight(),
                imageableType: 'album',
                albumId: $album->getId(),
            );
            $this->entityManager->beginTransaction();
            $transactionStarted = true;
            // Reading the file took its time: the album can be gone, or have the cover that an administrator chose.
            $this->albumService->lockInIdOrder([$album->getId()]);
            $stored = $this->albumService->findFreshByUuid($album->getId());
            if ($stored === null || $stored->getCoverImageId() !== null) {
                $this->entityManager->rollback();
                $transactionStarted = false;
                $this->storage->delete($storedFile->getPath());
                $this->log('debug', 'Album is gone or got a cover meanwhile, dropping the extracted one', [
                    'album_id' => $album->getId()->toString(),
                ]);

                return;
            }
            $this->imagePort->save($image);
            $stored->setCoverImage($image->getId());
            $this->albumService->save($stored);
            $commitAttempted = true;
            $this->entityManager->commit();
        } catch (\Throwable $e) {
            $rolledBack = false;
            if ($transactionStarted) {
                try {
                    $this->entityManager->rollback();
                    $rolledBack = true;
                } catch (\Throwable $rollbackError) {
                    $this->log('error', 'Cover image rollback failed', [
                        'album_id' => $album->getId()->toString(),
                        'error' => $rollbackError->getMessage(),
                    ]);
                }
            }
            try {
                $this->entityManager->clear();
            } catch (\Throwable $clearError) {
                $this->log('error', 'Failed to clear cover image persistence state', [
                    'album_id' => $album->getId()->toString(),
                    'error' => $clearError->getMessage(),
                ]);
            }
            // A failed commit can have succeeded remotely. Retain its file until
            // reconciliation instead of breaking a possibly committed image.
            if (!$commitAttempted && (!$transactionStarted || $rolledBack)) {
                try {
                    $this->storage->delete($storedFile->getPath());
                } catch (\Throwable $cleanupError) {
                    $this->log('error', 'Failed to clean up uncommitted cover image', [
                        'path' => $storedFile->getPath(),
                        'error' => $cleanupError->getMessage(),
                    ]);
                }
            }
            $this->log('error', 'Failed to persist cover image for album', [
                'album_id' => $album->getId()->toString(),
                'path' => $storedFile->getPath(),
                'cleanup_deferred' => $commitAttempted || ($transactionStarted && !$rolledBack),
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }

        $this->log('info', 'Cover image extracted for album', [
            'album_id' => $album->getId()->toString(),
            'image_id' => $image->getId()->toString(),
            'path' => $storedFile->getPath(),
        ]);
    }

    private function extractCover(Uuid $albumId, Uuid $libraryId): ?CoverArt
    {
        try {
            $songs = $this->songService->findByAlbum($albumId, limit: 1);
            if ($songs === []) {
                return null;
            }

            $path = $this->libraryFile($albumId, $libraryId, $songs[0]->getPath());
            if ($path === null || !is_readable($path)) {
                return null;
            }

            $metadata = $this->metadataReader->readMetadata($path);

            if ($metadata === null) {
                return null;
            }

            return $metadata->getFrontCover();
        } catch (\Throwable $e) {
            $this->log('warning', 'Failed to extract cover for album', [
                'album_id' => $albumId->toString(),
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /** The song's file resolved inside the album's library, or null when it is missing there or a link leads out of it. */
    private function libraryFile(Uuid $albumId, Uuid $libraryId, string $path): ?string
    {
        try {
            return $this->libraryFiles->resolve($libraryId, $path);
        } catch (\InvalidArgumentException $unavailable) {
            $this->log('warning', 'Song file is not inside its library, skipping cover extraction', [
                'album_id' => $albumId->toString(),
                'error' => $unavailable->getMessage(),
            ]);

            return null;
        }
    }

    /** @param array<string, mixed> $context */
    private function log(string $level, string $message, array $context): void
    {
        try {
            $this->logger->{$level}($message, $context);
        } catch (\Throwable) {
            // Diagnostics cannot acknowledge failed work or undo a committed cover.
        }
    }
}

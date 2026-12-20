<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MovieArtwork;

use App\Catalog\Application\Command\Cover\CoverImageView;
use App\Catalog\Application\Command\MovieArtwork\MovieArtworkKind;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Application\Service\CatalogInput;
use App\Catalog\Application\Service\CoverImageDiscarder;
use App\Catalog\Domain\Model\Movie;
use App\Filesystem\Application\Port\MimeDetectorPortInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Stores and removes a movie's uploaded poster and backdrop. Each upload has its own storage path,
 * so replacing artwork never overwrites the file it replaces. Only images under the movie's own
 * artwork path are deleted; provider artwork and video sidecar images are left untouched when a
 * movie stops pointing at them.
 */
final readonly class MovieArtworkStore
{
    public const int MAX_SIZE = 10 * 1024 * 1024;

    private const array EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private MoviePortInterface $movies,
        private ImagePortInterface $images,
        private StoragePortInterface $storage,
        private MimeDetectorPortInterface $mimeDetector,
        private TransactionPortInterface $transaction,
        private CoverImageDiscarder $discarder,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws InvalidInputException when the public ID or the uploaded image is invalid
     * @throws NotFoundException     when no movie has the public ID
     */
    public function set(string $publicId, MovieArtworkKind $kind, string $path): CoverImageView
    {
        $movie = $this->movie($publicId);
        [$mimeType, $extension] = $this->inspect($path);
        $dimensions = @getimagesize($path);

        $relativePath = sprintf(
            'images/movie/%s/%s.%s',
            $movie->getId()->toString(),
            Uuid::generate()->toString(),
            $extension,
        );
        $stored = $this->storage->store($path, $relativePath);
        $image = Image::create(
            path: $stored->getPath(),
            extension: $extension,
            mimeType: $mimeType,
            size: $stored->getSize(),
            width: $dimensions !== false ? $dimensions[0] : 0,
            height: $dimensions !== false ? $dimensions[1] : 0,
            imageableType: 'movie',
            libraryId: $movie->getLibraryId(),
        );
        $previous = $this->managedImage($movie, $kind);

        $saved = false;
        try {
            $this->transaction->run(function () use ($image, $movie, $kind, &$saved): void {
                $this->images->save($image);
                $url = '/api/images/' . $image->getPublicId()->toString() . '/file';
                if ($kind === MovieArtworkKind::Poster) {
                    $movie->setPosterUrl($url);
                } else {
                    $movie->setBackdropUrl($url);
                }
                $movie->lockField($kind->field());
                $this->movies->save($movie);
                $saved = true;
            });
        } catch (Throwable $exception) {
            // A failed commit may have stored the movie already; keep the file in that case too.
            if (!$saved) {
                $this->removeUncommittedFile($stored->getPath());
            }

            throw $exception;
        }

        if ($previous !== null) {
            $this->discarder->discard($previous->getId());
        }

        return new CoverImageView(
            publicId: $image->getPublicId()->toString(),
            size: $image->getSize(),
            width: $image->getWidth(),
            height: $image->getHeight(),
        );
    }

    /**
     * @throws InvalidInputException when the public ID is malformed
     * @throws NotFoundException     when no movie has the public ID or it has no such artwork
     */
    public function remove(string $publicId, MovieArtworkKind $kind): void
    {
        $movie = $this->movie($publicId);
        $current = $kind === MovieArtworkKind::Poster ? $movie->getPosterUrl() : $movie->getBackdropUrl();
        if ($current === null || trim($current) === '') {
            throw new NotFoundException(sprintf('Movie "%s" has no %s.', $publicId, strtolower($kind->label())));
        }

        $previous = $this->managedImage($movie, $kind);
        if ($kind === MovieArtworkKind::Poster) {
            $movie->setPosterUrl(null);
        } else {
            $movie->setBackdropUrl(null);
        }
        $movie->lockField($kind->field());
        $this->movies->save($movie);

        if ($previous !== null) {
            $this->discarder->discard($previous->getId());
        }
    }

    /**
     * @throws InvalidInputException when the public ID is malformed
     * @throws NotFoundException     when no movie has the public ID
     */
    private function movie(string $publicId): Movie
    {
        $id = CatalogInput::publicId($publicId);
        $movie = $this->movies->findByPublicId($id);
        if ($movie === null) {
            throw new NotFoundException(sprintf('Movie "%s" not found.', $publicId));
        }

        return $movie;
    }

    /**
     * @return array{string, string} the detected MIME type and the extension it is stored with
     *
     * @throws InvalidInputException when the file is missing, unreadable, too large or not a supported image
     */
    private function inspect(string $path): array
    {
        $size = is_file($path) && is_readable($path) ? filesize($path) : false;
        if ($size === false) {
            throw new InvalidInputException('The artwork file does not exist or cannot be read.');
        }
        if ($size > self::MAX_SIZE) {
            throw new InvalidInputException('File size exceeds maximum of 10 MB.');
        }
        $mimeType = $this->mimeDetector->detect($path);
        if (!isset(self::EXTENSIONS[$mimeType])) {
            throw new InvalidInputException(sprintf('Unsupported image type "%s". Allowed: jpeg, png, webp.', $mimeType));
        }

        return [$mimeType, self::EXTENSIONS[$mimeType]];
    }

    /** The image uploaded for this movie's slot, if the stored URL names one of its uploads. */
    private function managedImage(Movie $movie, MovieArtworkKind $kind): ?Image
    {
        $url = $kind === MovieArtworkKind::Poster ? $movie->getPosterUrl() : $movie->getBackdropUrl();
        if ($url === null || preg_match('#^/api/images/([^/?]+)/file(?:\\?.*)?$#D', $url, $matches) !== 1) {
            return null;
        }
        try {
            $imagePublicId = CatalogInput::publicId($matches[1]);
        } catch (InvalidInputException) {
            return null;
        }
        $image = $this->images->findByPublicId($imagePublicId);
        if ($image === null || $image->getImageableType() !== 'movie') {
            return null;
        }
        $prefix = sprintf('images/movie/%s/', $movie->getId()->toString());
        if (!str_starts_with($image->getPath(), $prefix)) {
            return null;
        }

        return $image;
    }

    private function removeUncommittedFile(string $path): void
    {
        try {
            $this->storage->delete($path);
        } catch (Throwable $exception) {
            $this->logger->error('Failed to remove the file of movie artwork that was not saved', [
                'path' => $path,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}

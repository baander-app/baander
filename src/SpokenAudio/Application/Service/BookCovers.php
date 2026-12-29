<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Application\Port\StoragePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\BookCoverSource;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Port\BookSidecarsInterface;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\BookField;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Keeps the covers of audiobooks as images of their library, which decides who may see them. A cover
 * is read after its book was stored, because only then is it known which files are the book.
 */
final readonly class BookCovers
{
    public const int MAX_BYTES = 10_485_760;

    private const array EXTENSIONS = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    public function __construct(
        private AudiobookRepositoryInterface $books,
        private BookSidecarsInterface $sidecars,
        private AudioFileReaderInterface $reader,
        private LibraryMediaFilesInterface $mediaFiles,
        private StoragePortInterface $storage,
        private ImagePortInterface $images,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {}

    /** Shows the picture of the book's folder, or else the first one in its files, unless a cover was chosen. */
    public function refresh(Uuid $libraryId, BookCoverSource $source): void
    {
        $book = $this->books->find($source->bookId);
        if ($book === null || $book->isLocked(BookField::Cover)) {
            return;
        }
        $picture = $this->picture($libraryId, $source);
        $hash = $picture === null ? null : hash('xxh128', $picture);
        if ($hash === $book->getCoverHash() && ($hash === null) === ($book->getCoverImageId() === null)) {
            return;
        }
        $image = $picture === null ? null : $this->store($libraryId, $picture);
        $this->replace($book, $image, static fn (Audiobook $book): bool => !$book->isLocked(BookField::Cover), static function (Audiobook $book) use ($image, $hash): void {
            $book->showCover($image?->getId(), $hash);
        });
    }

    /**
     * Shows a picture that an administrator chose, for good.
     *
     * @return bool false when the bytes are no JPEG, PNG or WebP picture
     */
    public function choose(Audiobook $book, string $picture): bool
    {
        if (self::kind($picture) === null) {
            return false;
        }
        $image = $this->store($book->getLibraryId(), $picture);
        $this->replace($book, $image, static fn (): bool => true, static function (Audiobook $book) use ($image): void {
            $book->chooseCover($image->getId());
        });

        return true;
    }

    /** Removes images that no book shows any more, after the commit. */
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
                $this->logger->error('Failed to remove the former cover of an audiobook.', ['image' => $imageId->toString(), 'exception' => $failure]);
            }
        }
    }

    /**
     * @param callable(Audiobook): bool $isWanted asked under the lock, because a cover can have been chosen in the meantime
     * @param callable(Audiobook): void $show
     */
    private function replace(Audiobook $book, ?Image $image, callable $isWanted, callable $show): void
    {
        try {
            $former = $this->transaction->run(function () use ($book, $image, $isWanted, $show): Uuid|false|null {
                $this->books->lockLibrary($book->getLibraryId());
                $locked = $this->books->find($book->getId());
                if ($locked === null || !$isWanted($locked)) {
                    return false;
                }
                if ($image !== null) {
                    $this->images->save($image);
                }
                $former = $locked->getCoverImageId();
                $show($locked);
                $this->books->save($locked);

                return $former;
            });
        } catch (Throwable $failure) {
            if ($image !== null) {
                $this->discard($image);
            }

            throw $failure;
        }
        if ($former instanceof Uuid) {
            $this->remove($former);
        } elseif ($former === false && $image !== null) {
            $this->discard($image);
        }
    }

    private function picture(Uuid $libraryId, BookCoverSource $source): ?string
    {
        $picture = $source->folder === null ? null : $this->sidecars->picture($libraryId, $source->folder);
        if ($picture !== null && self::kind($picture) !== null) {
            return $picture;
        }
        foreach ($source->files as $path) {
            $path = $this->mediaFiles->realPath($libraryId, $path);
            $picture = $path === null ? null : $this->reader->picture($path);
            if ($picture !== null && strlen($picture) <= self::MAX_BYTES && self::kind($picture) !== null) {
                return $picture;
            }
        }

        return null;
    }

    /** Stores the file only; its row is written in the transaction that uses it. */
    private function store(Uuid $libraryId, string $picture): Image
    {
        [$width, $height, $type] = self::kind($picture) ?? throw new LogicException('Only pictures are stored as covers.');
        $stored = $this->storage->storeFromBytes(
            $picture,
            sprintf('images/audiobook/%s/%s.%s', $libraryId->toString(), Uuid::v7()->toString(), self::EXTENSIONS[$type]),
        );

        return Image::create(
            path: $stored->getPath(),
            extension: self::EXTENSIONS[$type],
            mimeType: image_type_to_mime_type($type),
            size: $stored->getSize(),
            width: $width,
            height: $height,
            imageableType: 'audiobook',
            libraryId: $libraryId,
        );
    }

    /** @return array{int, int, int}|null width, height and image type */
    private static function kind(string $picture): ?array
    {
        $size = @getimagesizefromstring($picture);

        return $size !== false && isset(self::EXTENSIONS[$size[2]]) ? [$size[0], $size[1], $size[2]] : null;
    }

    private function discard(Image $image): void
    {
        try {
            $this->storage->delete($image->getPath());
        } catch (Throwable $failure) {
            $this->logger->error('Failed to remove the picture of an audiobook that is not used.', ['path' => $image->getPath(), 'exception' => $failure]);
        }
    }
}

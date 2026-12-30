<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\BookCoverSource;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Port\BookSidecarsInterface;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\BookField;
use Throwable;

/**
 * Keeps the covers of audiobooks as images of their library, which decides who may see them. A cover
 * is read after its book was stored, because only then is it known which files are the book.
 */
final readonly class BookCovers
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private BookSidecarsInterface $sidecars,
        private AudioFileReaderInterface $reader,
        private LibraryMediaFilesInterface $mediaFiles,
        private CoverImages $covers,
        private ImagePortInterface $images,
        private TransactionPortInterface $transaction,
    ) {}

    /** Shows the picture of the book's folder, or else the first one in its files, unless a cover was chosen. */
    public function refresh(Uuid $libraryId, BookCoverSource $source): void
    {
        $book = $this->books->find($source->bookId);
        if ($book === null || $book->isLocked(BookField::Cover)) {
            return;
        }
        $picture = $this->picture($libraryId, $source);
        $hash = $picture?->hash();
        if ($hash === $book->getCoverHash() && ($hash === null) === ($book->getCoverImageId() === null)) {
            return;
        }
        $image = $picture === null ? null : $this->covers->store($libraryId, $picture, 'audiobook');
        $this->replace($book, $image, static fn (Audiobook $book): bool => !$book->isLocked(BookField::Cover), static function (Audiobook $book) use ($image, $hash): void {
            $book->showCover($image?->getId(), $hash);
        });
    }

    /** Shows a picture that an administrator chose, for good. */
    public function choose(Audiobook $book, CoverPicture $picture): void
    {
        $image = $this->covers->store($book->getLibraryId(), $picture, 'audiobook');
        $this->replace($book, $image, static fn (): bool => true, static function (Audiobook $book) use ($image): void {
            $book->chooseCover($image->getId());
        });
    }

    /** Removes images that no book shows any more, after the commit. */
    public function remove(Uuid ...$imageIds): void
    {
        $this->covers->remove(...$imageIds);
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
            $this->covers->discard($image);

            throw $failure;
        }
        if ($former instanceof Uuid) {
            $this->covers->remove($former);
        } elseif ($former === false) {
            $this->covers->discard($image);
        }
    }

    private function picture(Uuid $libraryId, BookCoverSource $source): ?CoverPicture
    {
        $picture = $source->folder === null ? null : $this->sidecars->picture($libraryId, $source->folder) |> CoverPicture::of(...);
        if ($picture !== null) {
            return $picture;
        }
        foreach ($source->files as $path) {
            $path = $this->mediaFiles->realPath($libraryId, $path);
            $picture = $path === null ? null : $this->reader->picture($path) |> CoverPicture::of(...);
            if ($picture !== null) {
                return $picture;
            }
        }

        return null;
    }
}

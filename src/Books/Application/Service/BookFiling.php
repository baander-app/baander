<?php

declare(strict_types=1);

namespace App\Books\Application\Service;

use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Books\Application\DTO\BookFileEntry;
use App\Books\Application\DTO\BookFileOutcome;
use App\Books\Application\DTO\FiledBookFile;
use App\Books\Application\Port\BookMarkStoreInterface;
use App\Books\Application\Port\BookPositionStoreInterface;
use App\Books\Domain\Model\Book;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Books\Domain\Service\BookFileName;
use App\Books\Domain\Service\BookText;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\FileContents;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use LogicException;

/**
 * Files a book. Files with the same text are one book, and what a book is called comes from all of its files. An
 * administrator's join or separation stays: a file that was placed never leaves its book. The caller holds the
 * library's lock in an open transaction.
 */
final readonly class BookFiling
{
    public function __construct(
        private BookRepositoryInterface $books,
        private BookPositionStoreInterface $positions,
        private BookMarkStoreInterface $marks,
        private LovePortInterface $loves,
        private LibraryMediaFilesInterface $mediaFiles,
        private BookCoverStore $covers,
    ) {
    }

    /**
     * A file is known by its contents first, then by its text and last by its path, so that members' places and
     * marks follow a file whose name another one took, or whose package a program wrote anew under another name.
     */
    public function file(Uuid $libraryId, BookFileEntry $entry): FiledBookFile
    {
        $path = $entry->file->absolutePath;
        $atPath = $this->books->findFilesByPaths($libraryId, [$path])[$path] ?? null;
        $file = $atPath?->getHash() === $entry->file->hash ? $atPath : $this->movedFile($libraryId, $entry);
        $contents = $file?->getHash() === $entry->file->hash && $file->getContents()->isComplete(PreparedBooksInterface::VERSION) ? null : $entry;
        if ($contents !== null && $contents->read === null) {
            return new FiledBookFile(BookFileOutcome::Unread);
        }

        $described = $contents === null ? null : $this->storeCoverAndDescribe($contents);
        $formerCovers = [];
        if ($atPath !== null && $atPath !== $file) {
            $places = $this->newPlaces($libraryId, $atPath, $file);
            if ($file === null && $places === [[$atPath, null]] && !$this->losesItsText($atPath, $described)) {
                $file = $atPath;
            } else {
                foreach ($places as [$moved, $newPath]) {
                    $formerCovers[] = $newPath === null
                        ? $this->remove($moved)
                        : $this->update($moved, $newPath, substr($newPath, strlen(self::rootOf($moved))), null, null);
                }
            }
        }
        if ($file === null) {
            $this->add($libraryId, $entry, $described);
        } else {
            $formerCovers[] = $this->update($file, $path, $entry->file->relativePath, $contents, $described);
        }

        return new FiledBookFile(BookFileOutcome::Filed, $contents !== null, array_filter($formerCovers) |> array_values(...));
    }

    /** Names the book after its files: those that are there, the oldest first, and then those that were deleted. */
    private function describe(Book $book): void
    {
        $facts = new BookFacts();
        $all = $this->books->findFilesOfBook($book->getId());
        $found = $this->found($book->getLibraryId(), $all);
        $files = [...$found, ...array_filter($all, static fn (BookFile $file): bool => !in_array($file, $found, true))];
        foreach ($files as $file) {
            $facts = $facts->completedFrom($file->getContents()->stated);
        }
        foreach ($files as $file) {
            $facts = $facts->completedFrom(BookFileName::read($file->getRelativePath()));
        }
        if ($book->describe($facts)) {
            $this->books->save($book);
        }
    }

    /** Joins as an administrator decided: no import takes the files apart again. */
    public function joinForGood(Book $joined, Book $book): void
    {
        $this->join($joined, $book);
        $this->place($book);
    }

    /**
     * Makes a file a book of its own for good. The members' places and marks stay in the other book, where they
     * were made.
     */
    public function separate(BookFile $file, Book $book): Book
    {
        $stated = $file->getContents()->stated->completedFrom(BookFileName::read($file->getRelativePath()));
        $separated = Book::create($book->getLibraryId(), $stated);
        $this->books->add($separated);
        $file->placeIn($separated->getId());
        $this->books->saveFile($file);
        // The others too, because the next import would find the same text in the new book.
        $this->place($book);
        $this->describe($book);

        return $separated;
    }

    /**
     * Moves files and the members' places, marks and loves of one book into another, and removes a book that has no
     * file left.
     *
     * @param ?BookFile $file the only one to move; null for all
     */
    private function join(Book $joined, Book $book, ?BookFile $file = null): void
    {
        $this->hold($joined, $book);
        $this->positions->join($joined->getId(), $book->getId());
        $this->marks->join($joined->getId(), $book->getId());
        $this->loves->move(LoveKind::Book, $joined->getId(), $book->getId());
        foreach ($file === null ? $this->books->findFilesOfBook($joined->getId()) : [$file] as $moved) {
            $moved->moveTo($book->getId());
            $this->books->saveFile($moved);
        }
        if ($this->books->findFilesOfBook($joined->getId()) === []) {
            $this->books->remove($joined);
        } else {
            $this->describe($joined);
        }
        $this->describe($book);
    }

    private function place(Book $book): void
    {
        foreach ($this->books->findFilesOfBook($book->getId()) as $file) {
            if (!$file->isPlaced()) {
                $file->placeIn($book->getId());
                $this->books->saveFile($file);
            }
        }
    }

    /**
     * Locks the books with all places and then all marks in them, before the first change to any. An account
     * deletion locks those of its member in this order, while a write or a cascade reaches the marks after it
     * changed places, and in the order of its scan. The loves need no order: a book has one for each member.
     */
    private function hold(Book ...$books): void
    {
        $ids = array_map(static fn (Book $book): Uuid => $book->getId(), $books);
        $this->positions->holdAll(...$ids);
        $this->marks->holdAll(...$ids);
    }

    private function movedFile(Uuid $libraryId, BookFileEntry $entry): ?BookFile
    {
        $left = static fn (BookFile $file): bool => in_array($file->getPath(), $entry->leftPaths, true);
        $digest = $entry->read === null ? null : BookText::digest($entry->read->sections);

        return array_find($this->books->findFilesByHashes($libraryId, [$entry->file->hash]), $left)
            ?? ($digest === null ? null : array_find($this->books->findFilesByText($libraryId, $digest), $left));
    }

    /**
     * Where the contents of a file are now whose path another one took. Files whose names were swapped, or moved
     * on by one, give way to each other in turn; the last one goes to a free path, to that of the incoming file,
     * or nowhere, when a file took the place of its contents.
     *
     * @return non-empty-list<array{BookFile, string|null}>
     */
    private function newPlaces(Uuid $libraryId, BookFile $file, ?BookFile $incoming): array
    {
        $places = [];
        $leaving = $incoming === null ? [] : [$incoming->getId()->toString()];
        while (true) {
            $leaving[] = $file->getId()->toString();
            $paths = array_filter(
                $this->mediaFiles->findAvailablePathsByHash($libraryId, $file->getHash()),
                static fn (string $path): bool => str_starts_with($path, self::rootOf($file)),
            );
            $holders = $this->books->findFilesByPaths($libraryId, array_values($paths));
            $free = array_find(
                $paths,
                static fn (string $path): bool => !isset($holders[$path]) || in_array($holders[$path]->getId()->toString(), $leaving, true),
            );
            $taken = array_find($paths, static fn (string $path): bool => isset($holders[$path]) && $holders[$path]->getHash() !== $file->getHash());
            $places[] = [$file, $free ?? $taken];
            if ($free !== null || $taken === null) {
                return $places;
            }
            $file = $holders[$taken];
        }
    }

    /** Whether the new contents at the path of a file are another book than the one that its other files hold. */
    private function losesItsText(BookFile $file, ?FileContents $contents): bool
    {
        $former = $file->getContents();

        return !$file->isPlaced() && $contents?->hasTextOf($former) !== true && array_any(
            $this->otherFiles($file),
            static fn (BookFile $other): bool => $other->getHash() === $file->getHash() || $other->getContents()->hasTextOf($former),
        );
    }

    /**
     * The other files of the book that are there. One that was deleted stays with its book, so that the book returns
     * with it, but no member can read it.
     *
     * @return list<BookFile>
     */
    public function otherFiles(BookFile $file): array
    {
        $others = array_filter($this->books->findFilesOfBook($file->getBookId()), static fn (BookFile $other): bool => !$other->getId()->equals($file->getId()));

        return $this->found($file->getState()->libraryId, array_values($others));
    }

    /**
     * @param list<BookFile> $files of the library
     *
     * @return list<BookFile> those that the last scan found with their contents
     */
    private function found(Uuid $libraryId, array $files): array
    {
        $paths = array_map(static fn (BookFile $file): string => $file->getPath(), $files);
        $hashes = $paths === [] ? [] : $this->mediaFiles->findAvailableHashesByPaths($libraryId, $paths);

        return array_filter($files, static fn (BookFile $file): bool => ($hashes[$file->getPath()] ?? null) === $file->getHash()) |> array_values(...);
    }

    private function add(Uuid $libraryId, BookFileEntry $entry, ?FileContents $contents): void
    {
        if ($contents === null || $entry->read === null) {
            throw new LogicException('A file without a stored one has to be read.');
        }
        $book = $this->bookHolding($libraryId, $entry->file->hash, $contents);
        if ($book === null) {
            $book = Book::create($libraryId, $contents->stated->completedFrom(BookFileName::read($entry->file->relativePath)));
            $this->books->add($book);
        }
        $file = BookFile::create(
            bookId: $book->getId(),
            libraryId: $libraryId,
            path: $entry->file->absolutePath,
            relativePath: $entry->file->relativePath,
            hash: $entry->file->hash,
            size: $entry->file->size,
            contents: $contents,
        );
        $this->books->addFile($file);
        $this->books->replaceText($file, $entry->read->sections);
        $this->describe($book);
    }

    /**
     * @param BookFileEntry|null $entry null when the file keeps its contents
     *
     * @return Uuid|null the image of a cover that the file gave up
     */
    private function update(BookFile $file, string $path, string $relativePath, ?BookFileEntry $entry, ?FileContents $contents): ?Uuid
    {
        $renamed = $file->getPath() !== $path;
        if (!$renamed && $entry === null) {
            return null;
        }
        $former = $file->getContents();
        if ($renamed) {
            $file->relocate($path, $relativePath);
        }
        if ($entry !== null && $contents !== null) {
            $file->replaceContents($entry->file->hash, $entry->file->size, $contents);
            $this->books->replaceText($file, $entry->read->sections ?? []);
        }
        $this->books->saveFile($file);
        $this->settle($file);

        return $entry === null ? null : $former->coverImageId;
    }

    /**
     * Lets a book whose only file has the text of another one by now join that one, unless an administrator had a say
     * in it. A deleted file with the former text stays behind, where it can return.
     */
    private function settle(BookFile $file): void
    {
        $book = $this->books->find($file->getBookId()) ?? throw new LogicException('A file has no book.');
        $other = !$file->isPlaced() && !$book->isCorrected() && $this->otherFiles($file) === []
            ? $this->bookHolding($file->getState()->libraryId, $file->getHash(), $file->getContents(), except: $book)
            : null;
        if ($other === null) {
            $this->describe($book);
        } else {
            $this->join($book, $other, $file);
        }
    }

    /** Removes a file whose contents are gone and whose path another one took, with a book it was the last file of. */
    private function remove(BookFile $file): ?Uuid
    {
        $this->books->removeFile($file);
        $book = $this->books->find($file->getBookId());
        if ($book !== null && $this->books->findFilesOfBook($book->getId()) === []) {
            $this->hold($book);
            $this->books->remove($book);
        } elseif ($book !== null) {
            $this->describe($book);
        }

        return $file->getContents()->coverImageId;
    }

    /** The book of the oldest file with these contents or this text; one that no administrator placed goes first. */
    private function bookHolding(Uuid $libraryId, string $hash, FileContents $contents, ?Book $except = null): ?Book
    {
        $same = array_filter(
            [
                ...$this->books->findFilesByHashes($libraryId, [$hash]),
                ...($contents->textDigest === null ? [] : $this->books->findFilesByText($libraryId, $contents->textDigest)),
            ],
            static fn (BookFile $file): bool => $except === null || !$file->getBookId()->equals($except->getId()),
        );
        $file = array_find($same, static fn (BookFile $file): bool => !$file->isPlaced()) ?? array_first($same);

        return $file === null ? null : $this->books->find($file->getBookId());
    }

    private function storeCoverAndDescribe(BookFileEntry $entry): FileContents
    {
        $read = $entry->read ?? throw new LogicException('Only a file that was read has contents to describe.');
        if ($entry->cover !== null) {
            $this->covers->save($entry->cover);
        }
        $isReadable = $read->condition === BookCondition::Readable;

        return new FileContents(
            condition: $read->condition,
            stated: $read->stated,
            identifier: $read->identifier,
            layout: $read->layout,
            textDigest: $isReadable ? BookText::digest($read->sections) : null,
            numbering: $isReadable ? BookText::numbering($read->sections) : null,
            rules: PreparedBooksInterface::VERSION,
            coverImageId: $entry->cover?->getId(),
        );
    }

    /** The folder of the library as it was when the file was stored, with the separator at its end. */
    private static function rootOf(BookFile $file): string
    {
        return substr($file->getPath(), 0, -strlen($file->getRelativePath()));
    }
}

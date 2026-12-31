<?php

declare(strict_types=1);

namespace App\Books\Domain\Repository;

use App\Books\Domain\Model\Book;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\ValueObject\SectionText;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/** Keeps books with the files that hold them and the texts of these. */
interface BookRepositoryInterface
{
    /**
     * Holds back every other writer of the library's books until the open transaction ends, so that two
     * imports, or an import and a correction, never create one book twice.
     */
    public function lockLibrary(Uuid $libraryId): void;

    public function find(Uuid $id): ?Book;

    public function findByPublicId(PublicId $publicId): ?Book;

    /**
     * @param list<string> $paths
     *
     * @return array<string, BookFile> by path
     */
    public function findFilesByPaths(Uuid $libraryId, array $paths): array;

    /**
     * @param list<string> $hashes
     *
     * @return list<BookFile> the oldest first
     */
    public function findFilesByHashes(Uuid $libraryId, array $hashes): array;

    /** @return list<BookFile> the files with this text, the oldest first */
    public function findFilesByText(Uuid $libraryId, string $textDigest): array;

    /** @return list<BookFile> the oldest first */
    public function findFilesOfBook(Uuid $bookId): array;

    public function add(Book $book): void;

    public function save(Book $book): void;

    /** Removes a book whose files moved to another one, with the places and marks left in it. */
    public function remove(Book $book): void;

    public function addFile(BookFile $file): void;

    /** Two files may hold one path until the transaction ends. */
    public function saveFile(BookFile $file): void;

    public function removeFile(BookFile $file): void;

    /** @param list<SectionText> $sections none for a file that cannot be read */
    public function replaceText(BookFile $file, array $sections): void;
}

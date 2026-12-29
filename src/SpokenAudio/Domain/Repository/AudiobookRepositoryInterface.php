<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Repository;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\ValueObject\Chapter;

/** Keeps audiobooks with their files and the chapters of these. Lists of files begin with the oldest. */
interface AudiobookRepositoryInterface
{
    /**
     * Holds back every other writer of the library's audiobooks until the open transaction ends, so
     * that two imports, or an import and a correction, never create one book twice.
     */
    public function lockLibrary(Uuid $libraryId): void;

    public function find(Uuid $id): ?Audiobook;

    public function findByPublicId(PublicId $publicId): ?Audiobook;

    /**
     * @param list<string> $ids
     *
     * @return array<string, Audiobook> by ID
     */
    public function findByIds(array $ids): array;

    /**
     * The files at one of the paths, and those with one of the digests of a whole file or of its audio.
     *
     * @param list<string> $paths
     * @param list<string> $hashes
     * @param list<string> $audioHashes
     *
     * @return list<AudiobookFile>
     */
    public function findFilesLike(Uuid $libraryId, array $paths, array $hashes = [], array $audioHashes = []): array;

    /**
     * @param list<string> $importFolders
     *
     * @return list<AudiobookFile>
     */
    public function findFilesInFolders(Uuid $libraryId, array $importFolders): array;

    /**
     * @param list<string> $bookIds
     *
     * @return list<AudiobookFile>
     */
    public function findFilesOfBooks(array $bookIds): array;

    /**
     * @param list<string> $folders
     *
     * @return list<string> those below which another folder holds a file of a book
     */
    public function findFoldersWithBooksBelow(Uuid $libraryId, array $folders): array;

    /**
     * @param list<string> $fileIds
     *
     * @return array<string, list<Chapter>> by file ID, with times from the beginning of the file
     */
    public function findChapters(array $fileIds): array;

    public function add(Audiobook $book): void;

    public function save(Audiobook $book): void;

    /** Removes a book whose files moved to others. */
    public function remove(Audiobook $book): void;

    public function addFile(AudiobookFile $file): void;

    /** Two files may hold one path until the transaction ends. */
    public function saveFile(AudiobookFile $file): void;

    public function removeFile(AudiobookFile $file): void;

    /** @param list<Chapter> $chapters */
    public function replaceChapters(AudiobookFile $file, array $chapters): void;
}

<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedBooks;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/**
 * Files audio files into books. It first finds out which stored file each one is, and then leaves it
 * to BookShelves which files are one book. The caller holds the library's lock in an open transaction.
 */
final readonly class BookFiling
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private FileRecognition $recognition,
        private BookShelves $shelves,
    ) {}

    public function import(Uuid $libraryId, PreparedBooks $entry): FiledBooks
    {
        /** @var FilesAtWork<AudiobookFile> $files */
        $files = new FilesAtWork();
        $found = $this->recognition->recognize($libraryId, $this->books, $entry->files, $entry->leftPaths, $files, self::isOfAnotherBook(...));
        if ($found->unread !== []) {
            return new FiledBooks(unread: $found->unread);
        }

        $formerFolders = self::importFolders($found->matches);
        $filedAs = [];
        foreach ($entry->files as $index => $prepared) {
            $filedAs[$index] = $this->fileFor($libraryId, $prepared, $found->matches[$index] ?? null, $found->contents[$index], $files);
        }
        $filed = $this->shelves->arrange($libraryId, $files, [...array_map(strval(...), array_keys($entry->described)), ...$formerFolders], [], $entry->described);

        foreach ($entry->files as $index => $prepared) {
            $this->fileChapters($filedAs[$index], $prepared, $found->twins[$index] ?? null);
        }

        return $filed;
    }

    /** One file at a time, because the lists of all files of a message can be more than memory holds. */
    private function fileChapters(AudiobookFile $file, PreparedAudioFile $entry, ?AudiobookFile $twin): void
    {
        $id = $file->getId()->toString();
        if ($twin?->getId()->equals($file->getId()) === true) {
            return;
        }
        $chapters = $entry->read !== null || $twin === null
            ? $entry->read->chapters ?? []
            : $this->books->findChapters([$twin->getId()->toString()])[$twin->getId()->toString()] ?? [];
        if ($chapters != ($this->books->findChapters([$id])[$id] ?? [])) {
            $this->books->replaceChapters($file, $chapters);
        }
    }

    private static function isOfAnotherBook(AudiobookFile $file, PreparedAudioFile $entry): bool
    {
        return BookGrouping::haveOtherAlbums($file->forGrouping(), new SpokenAudioFile($entry->file->relativePath, album: $entry->read?->contents->tags->album));
    }

    /** Keeps the files of two books together in the first one for good, and removes the other. */
    public function join(Audiobook $book, Audiobook $joined): FiledBooks
    {
        return $this->place($book->getLibraryId(), [
            $book->getId()->toString() => $this->books->findFilesOfBooks([$book->getId()->toString(), $joined->getId()->toString()]),
        ]);
    }

    /**
     * Makes some files of a book a book of its own for good.
     *
     * @param non-empty-list<AudiobookFile> $leaving
     * @param non-empty-list<AudiobookFile> $staying
     *
     * @return array{Audiobook, FiledBooks} the new book
     */
    public function split(Audiobook $book, array $leaving, array $staying): array
    {
        $split = Audiobook::create($book->getLibraryId(), $book->getFacts());
        $this->books->add($split);

        return [$split, $this->place($book->getLibraryId(), [$split->getId()->toString() => $leaving, $book->getId()->toString() => $staying])];
    }

    /** @param array<string, list<AudiobookFile>> $filesOfBooks by book ID */
    private function place(Uuid $libraryId, array $filesOfBooks): FiledBooks
    {
        /** @var FilesAtWork<AudiobookFile> $files */
        $files = new FilesAtWork();
        $formerBooks = [];
        foreach ($filesOfBooks as $bookId => $placed) {
            $files->load($placed);
            foreach ($placed as $file) {
                $formerBooks[] = $file->getBookId()->toString();
                $file->placeIn(Uuid::fromString($bookId));
                $files->markChanged($file);
            }
        }

        return $this->shelves->arrange($libraryId, $files, self::importFolders($files->all()), $formerBooks);
    }

    /**
     * @param array<AudiobookFile> $files
     *
     * @return list<string>
     */
    private static function importFolders(array $files): array
    {
        return array_map(static fn (AudiobookFile $file): ?string => $file->getImportFolder(), $files)
            |> (static fn (array $folders): array => array_filter($folders, is_string(...)))
            |> array_values(...);
    }

    /** @param FilesAtWork<AudiobookFile> $files */
    private function fileFor(
        Uuid $libraryId,
        PreparedAudioFile $entry,
        ?AudiobookFile $known,
        AudioFileContents $contents,
        FilesAtWork $files,
    ): AudiobookFile {
        $found = $entry->file;
        if ($known === null) {
            // Until the shelves are arranged the file stands for a book of its own.
            $file = AudiobookFile::create(new Uuid(), $libraryId, $found->absolutePath, $found->relativePath, $found->hash, $found->size, $contents);
            $files->add($file);

            return $file;
        }
        $moved = $known->relocate($found->absolutePath, $found->relativePath);
        $replaced = $known->replaceContents($found->hash, $found->size, $contents);
        if ($moved || $replaced) {
            $files->markChanged($known);
        }

        return $known;
    }
}

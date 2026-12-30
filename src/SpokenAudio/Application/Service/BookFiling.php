<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedBooks;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\Service\FileMatching;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\FoundAudio;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/**
 * Files audio files into books. It first finds out which stored file each one is, and then leaves it
 * to BookShelves which files are one book. The caller holds the library's lock in an open transaction.
 */
final readonly class BookFiling
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private LibraryMediaFilesInterface $mediaFiles,
        private FileMatching $matching,
        private BookShelves $shelves,
    ) {}

    public function import(Uuid $libraryId, PreparedBooks $entry): FiledBooks
    {
        $files = new FilesAtWork();
        $files->load($this->books->findFilesLike(
            $libraryId,
            array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $entry->files),
            array_map(static fn (PreparedAudioFile $entry): string => $entry->file->hash, $entry->files),
            array_map(static fn (PreparedAudioFile $entry): ?string => $entry->read?->contents->audioHash, $entry->files)
                |> (static fn (array $hashes): array => array_filter($hashes, is_string(...)))
                |> array_values(...),
        ));
        $stored = $files->all();
        $found = self::found($entry->files, $stored);
        $matches = $this->matching->match($found, $stored, [...$entry->leftPaths, ...self::pathsWithOtherAudio($found, $stored)]);
        $matches += $this->resettle($libraryId, $entry->files, $matches, $files);

        /** @var array<string, array{AudiobookFile, AudioFileContents}> $known by the digest of the file */
        $known = [];
        foreach ($stored as $file) {
            $known[$file->getHash()] ??= [$file, $file->getContents()];
        }
        $unread = array_filter($entry->files, static fn (PreparedAudioFile $entry): bool => $entry->read === null && !isset($known[$entry->file->hash]));
        if ($unread !== []) {
            return new FiledBooks(unread: array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $unread) |> array_values(...));
        }

        $formerFolders = self::importFolders($matches);
        $storedChapters = $this->books->findChapters(array_map(static fn (AudiobookFile $file): string => $file->getId()->toString(), $stored));
        $chapters = [];
        foreach ($entry->files as $index => $prepared) {
            [$source, $contents] = $known[$prepared->file->hash] ?? [null, null];
            $file = $this->fileFor($libraryId, $prepared, $matches[$index] ?? null, $prepared->read->contents ?? $contents, $files);
            $chapters[] = [$file, $prepared->read !== null ? $prepared->read->chapters : $storedChapters[$source?->getId()->toString() ?? ''] ?? []];
        }
        $filed = $this->shelves->arrange($libraryId, $files, [...array_map(strval(...), array_keys($entry->described)), ...$formerFolders], [], $entry->described);

        foreach ($chapters as [$file, $list]) {
            if ($list != ($storedChapters[$file->getId()->toString()] ?? [])) {
                $this->books->replaceChapters($file, $list);
            }
        }

        return $filed;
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

    /**
     * @param list<PreparedAudioFile> $entries
     * @param list<AudiobookFile>     $stored
     *
     * @return list<FoundAudio>
     */
    private static function found(array $entries, array $stored): array
    {
        $audioHashes = [];
        foreach ($stored as $file) {
            $audioHashes[$file->getHash()] = $file->getContents()->audioHash;
        }

        return array_map(static fn (PreparedAudioFile $entry): FoundAudio => new FoundAudio(
            $entry->file->absolutePath,
            $entry->file->hash,
            $entry->read !== null ? $entry->read->contents->audioHash : $audioHashes[$entry->file->hash] ?? null,
        ), $entries);
    }

    /**
     * The paths of stored files at which this message found other audio.
     *
     * @param list<FoundAudio>    $found
     * @param list<AudiobookFile> $stored
     *
     * @return list<string>
     */
    private static function pathsWithOtherAudio(array $found, array $stored): array
    {
        $audioHashes = array_column($found, 'audioHash', 'path');
        $paths = [];
        foreach ($stored as $file) {
            $path = $file->getPath();
            if ($path !== null && isset($audioHashes[$path]) && $audioHashes[$path] !== $file->getContents()->audioHash) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Decides about the stored files at whose paths other ones were found. Each goes to where its
     * contents are now, and a file that it finds there gives way in turn. One whose contents the file
     * index does not have takes the new contents at its path, when those are a new recording of the same
     * book. Else it is kept without a path: tags that changed together with the name changed its digest
     * too, and the import that brings its audio then finds it.
     *
     * @param list<PreparedAudioFile>   $entries
     * @param array<int, AudiobookFile> $matches by the index of the found file
     *
     * @return array<int, AudiobookFile> further matches
     */
    private function resettle(Uuid $libraryId, array $entries, array $matches, FilesAtWork $files): array
    {
        $indexes = array_flip(array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $entries));
        $settled = array_map(static fn (AudiobookFile $file): string => $file->getId()->toString(), $matches) |> array_flip(...);
        $displaced = array_filter(
            $files->all(),
            static fn (AudiobookFile $file): bool => isset($indexes[$file->getPath() ?? '']) && !isset($settled[$file->getId()->toString()]),
        ) |> array_values(...);

        $further = [];
        while ($displaced !== []) {
            $file = array_shift($displaced);
            $settled[$file->getId()->toString()] = true;
            $formerPath = (string) $file->getPath();
            $root = substr($formerPath, 0, -strlen($file->getRelativePath()));
            $paths = array_filter(
                $this->mediaFiles->findAvailablePathsByHash($libraryId, $file->getHash()),
                static fn (string $path): bool => !isset($indexes[$path]) && str_starts_with($path, $root),
            );
            $holders = $this->books->findFilesLike($libraryId, array_values($paths));
            $files->load($holders);
            $path = array_find($paths, static fn (string $path): bool => $files->atPath($path)?->getHash() !== $file->getHash());
            if ($path !== null) {
                $holder = $files->atPath($path);
                if ($holder !== null && !isset($settled[$holder->getId()->toString()])) {
                    $displaced[] = $holder;
                }
                $relativePath = substr($path, strlen($root));
                $file->relocate($path, $relativePath);
                $files->markChanged($file);
                continue;
            }

            $index = $indexes[$formerPath] ?? null;
            if ($index !== null && !isset($matches[$index]) && self::isNewRecordingOf($file, $entries[$index], $files)) {
                $further[$index] = $file;
            } else {
                $file->losePath();
                $files->markChanged($file);
            }
        }

        return $further;
    }

    private static function isNewRecordingOf(AudiobookFile $file, PreparedAudioFile $entry, FilesAtWork $files): bool
    {
        $contents = $entry->read?->contents;

        return $contents !== null
            && !BookGrouping::haveOtherAlbums($file->forGrouping(), new SpokenAudioFile($entry->file->relativePath, album: $contents->tags->album))
            && !array_any($files->all(), static fn (AudiobookFile $known): bool => $contents->audioHash !== null && $known->getContents()->audioHash === $contents->audioHash);
    }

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

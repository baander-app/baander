<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryFilesImport;
use App\Library\Application\Port\LibraryFilesIngestInterface;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FiledBooks;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\PreparedBooks;
use App\SpokenAudio\Application\Port\BookSidecarsInterface;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;

/**
 * Imports the files of an audiobook library. All files of a message are read first, because the
 * digest of an hour of audio takes about a second; one transaction then files them, since the books
 * of a folder depend on all of its files, or a few when their chapters are too many for one. The covers
 * follow, each in a transaction of its own.
 */
final readonly class AudiobookIngest implements LibraryFilesIngestInterface
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private AudioPreparation $preparation,
        private BookSidecarsInterface $sidecars,
        private BookFiling $filing,
        private BookCovers $covers,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
    ) {}

    #[\Override]
    public function imports(string $libraryType): bool
    {
        return $libraryType === LibraryType::Audiobook->value;
    }

    #[\Override]
    public function titled(Uuid $libraryId, array $files): array
    {
        return AudioPreparation::titled($libraryId, $this->books, $files);
    }

    #[\Override]
    public function import(Uuid $libraryId, string $libraryType, array $files): LibraryFilesImport
    {
        $described = $this->describedFolders($libraryId, $files);
        $sheets = self::cueSheets($files);
        // The scan's own observation of a file is newer than the stored one.
        $audio = [
            ...$this->storedFilesBeside($libraryId, $sheets),
            ...array_column(array_filter($files, static fn (DiscoveredFile $file): bool => $file->isAudio()), null, 'absolutePath'),
        ] |> array_values(...);

        $known = $this->preparation->hashesOfReadableFiles($libraryId, $this->books, $audio);
        // A sheet that is new says other chapters of a file that is not.
        $isRead = static fn (DiscoveredFile $file): bool => !isset($known[$file->hash]) || isset($sheets[self::withoutExtension($file->relativePath)]);
        $cueSheet = fn (DiscoveredFile $file): ?string => $this->sidecars->cueSheet($libraryId, $file->absolutePath);
        $failures = $imported = [];
        $hasAudio = false;
        foreach ($this->preparation->portions($libraryId, $audio, $isRead, $cueSheet, $failures) as $prepared) {
            $hasAudio = true;
            if (!$this->filePortion($libraryId, $prepared, $described)) {
                return new LibraryFilesImport($imported, $failures, held: true);
            }
            array_push($imported, ...array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $prepared));
        }
        // What lies beside the audio describes books also when the message brings nothing else.
        if (!$hasAudio && !$this->filePortion($libraryId, [], $described)) {
            return new LibraryFilesImport([], $failures, held: true);
        }

        return new LibraryFilesImport(
            array_diff(array_column($files, 'absolutePath'), array_column($failures, 'path')) |> array_values(...),
            $failures,
        );
    }

    /**
     * @param list<PreparedAudioFile>  $prepared
     * @param array<string, BookFacts> $described
     *
     * @return bool false when a delete with files holds the library
     */
    private function filePortion(Uuid $libraryId, array $prepared, array $described): bool
    {
        $filed = $this->file($libraryId, $prepared, $described);
        if ($filed->unread !== []) {
            // Another import gave the stored files other contents whose contents these were to take.
            $prepared = array_map(
                fn (PreparedAudioFile $entry): PreparedAudioFile => $entry->read === null
                    ? $this->preparation->read($libraryId, $entry->file, $this->sidecars->cueSheet($libraryId, $entry->file->absolutePath))
                    : $entry,
                $prepared,
            );
            $filed = $this->file($libraryId, $prepared, $described);
        }
        if ($filed->held) {
            return false;
        }
        // First, because only this attempt knows them: a cover that cannot be read makes the import start again.
        $this->covers->remove(...$filed->formerCovers);
        foreach ($filed->covers as $source) {
            $this->covers->refresh($libraryId, $source);
        }

        return true;
    }

    /**
     * What the files beside the audio say, for each folder of the message that can be that of a book.
     *
     * @param list<DiscoveredFile> $files
     *
     * @return array<string, BookFacts> by the folder below the library's
     */
    private function describedFolders(Uuid $libraryId, array $files): array
    {
        $described = [];
        foreach ($files as $file) {
            $folder = SpokenAudioFile::folderAbove($file->relativePath);
            $importFolder = BookGrouping::importFolder($folder);
            $root = substr($file->absolutePath, 0, -strlen($file->relativePath));
            while ($folder !== '' && !isset($described[$folder])) {
                $described[$folder] = $this->sidecars->describe($libraryId, $root . $folder);
                if ($folder === $importFolder) {
                    break;
                }
                $folder = SpokenAudioFile::folderAbove($folder);
            }
        }

        return $described;
    }

    /**
     * @param list<DiscoveredFile> $files
     *
     * @return array<string, string> the import folder of each cue sheet by its path without the extension
     */
    private static function cueSheets(array $files): array
    {
        $sheets = [];
        foreach ($files as $file) {
            if (strtolower($file->extension) === 'cue') {
                $sheets[self::withoutExtension($file->relativePath)] = BookGrouping::importFolder(SpokenAudioFile::folderAbove($file->relativePath));
            }
        }

        return $sheets;
    }

    /**
     * @param array<string, string> $sheets
     *
     * @return array<string, DiscoveredFile> by path
     */
    private function storedFilesBeside(Uuid $libraryId, array $sheets): array
    {
        $stored = $sheets === [] ? [] : $this->books->findFilesInFolders($libraryId, array_unique($sheets) |> array_values(...));
        $beside = [];
        foreach ($stored as $file) {
            $path = $file->getPath();
            if ($path !== null && isset($sheets[self::withoutExtension($file->getRelativePath())])) {
                $beside[$path] = new DiscoveredFile(
                    $path,
                    $file->getRelativePath(),
                    pathinfo($path, PATHINFO_EXTENSION),
                    $file->getState()->size,
                    0,
                    $file->getHash(),
                );
            }
        }

        return $beside;
    }

    private static function withoutExtension(string $path): string
    {
        return strtolower(SpokenAudioFile::folderAbove($path) . '/' . pathinfo($path, PATHINFO_FILENAME));
    }

    /**
     * @param list<PreparedAudioFile>  $prepared
     * @param array<string, BookFacts> $described
     */
    private function file(Uuid $libraryId, array $prepared, array $described): FiledBooks
    {
        $folders = array_keys($described) |> (static fn (array $folders): array => array_map(strval(...), $folders));
        $leftPaths = $this->preparation->leftPaths($libraryId, $this->books, $prepared, $this->books->findFilesInFolders($libraryId, $folders));

        return $this->transaction->run(function () use ($libraryId, $prepared, $described, $leftPaths): FiledBooks {
            if ($this->mediaFiles->isHeldByDeleteForImport($libraryId)) {
                return new FiledBooks(held: true);
            }
            $this->books->lockLibrary($libraryId);
            $hashes = $this->mediaFiles->lockAvailableHashesByPathsForImport(
                $libraryId,
                array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $prepared),
            );
            // A file that changed since the scan saw it is published again by the next one.
            $current = array_filter($prepared, static fn (PreparedAudioFile $entry): bool => ($hashes[$entry->file->absolutePath] ?? null) === $entry->file->hash);

            return $this->filing->import($libraryId, new PreparedBooks(array_values($current), $leftPaths, $described));
        });
    }
}

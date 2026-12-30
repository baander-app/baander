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
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Application\Port\BookSidecarsInterface;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookGrouping;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\SpokenAudioFile;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Imports the files of an audiobook library. All files of a message are read first, because the
 * digest of an hour of audio takes about a second; one transaction then files them, since the books
 * of a folder depend on all of its files. The covers follow, each in a transaction of its own.
 */
final readonly class AudiobookIngest implements LibraryFilesIngestInterface
{
    public function __construct(
        private AudiobookRepositoryInterface $books,
        private AudioFileReaderInterface $reader,
        private BookSidecarsInterface $sidecars,
        private BookFiling $filing,
        private BookCovers $covers,
        private LibraryMediaFilesInterface $mediaFiles,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {}

    #[\Override]
    public function imports(string $libraryType): bool
    {
        return $libraryType === LibraryType::Audiobook->value;
    }

    #[\Override]
    public function titled(Uuid $libraryId, array $files): array
    {
        $byPath = array_column($files, null, 'absolutePath');
        $known = $this->books->findFilesLike($libraryId, array_keys($byPath), array_column($files, 'hash'));
        $paths = array_map(static fn (AudiobookFile $file): string => $file->getPath(), $known);
        $hashes = array_map(static fn (AudiobookFile $file): string => $file->getHash(), $known);

        return array_filter(
            $byPath,
            static fn (DiscoveredFile $file): bool => in_array($file->absolutePath, $paths, true) || in_array($file->hash, $hashes, true),
        );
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

        $known = $this->hashesOfReadableFiles($libraryId, $audio);
        $prepared = $failures = [];
        foreach ($audio as $file) {
            // A sheet that is new says other chapters of a file that is not.
            $isRead = !isset($known[$file->hash]) || isset($sheets[self::withoutExtension($file->relativePath)]);
            try {
                $prepared[] = $isRead ? $this->read($libraryId, $file) : new PreparedAudioFile($file);
            } catch (Throwable $failure) {
                $this->logger->warning('Failed to read an audiobook file', ['path' => $file->absolutePath, 'exception' => $failure]);
                $failures[] = ['path' => $file->absolutePath, 'error' => $failure->getMessage()];
            }
        }

        $filed = $this->file($libraryId, $prepared, $described);
        if ($filed->unread !== []) {
            // Another import removed the stored files whose contents these were to take.
            $prepared = array_map(
                fn (PreparedAudioFile $entry): PreparedAudioFile => $entry->read === null ? $this->read($libraryId, $entry->file) : $entry,
                $prepared,
            );
            $filed = $this->file($libraryId, $prepared, $described);
        }
        if ($filed->held) {
            return new LibraryFilesImport([], $failures, held: true);
        }
        // First, because only this attempt knows them: a cover that cannot be read makes the import start again.
        $this->covers->remove(...$filed->formerCovers);
        foreach ($filed->covers as $source) {
            $this->covers->refresh($libraryId, $source);
        }

        return new LibraryFilesImport(
            array_diff(array_column($files, 'absolutePath'), array_column($failures, 'path')) |> array_values(...),
            $failures,
        );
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
     * @param list<DiscoveredFile> $files
     *
     * @return array<string, true> A file that could not be read is not among them: the server may have learned to since.
     */
    private function hashesOfReadableFiles(Uuid $libraryId, array $files): array
    {
        $hashes = [];
        foreach ($this->books->findFilesLike($libraryId, [], array_column($files, 'hash')) as $file) {
            if ($file->getContents()->isReadable()) {
                $hashes[$file->getHash()] = true;
            }
        }

        return $hashes;
    }

    /** @throws RuntimeException */
    private function read(Uuid $libraryId, DiscoveredFile $file): PreparedAudioFile
    {
        $path = $this->mediaFiles->realPath($libraryId, $file->absolutePath) ?? throw new RuntimeException('The file left the folder of its library.');

        return new PreparedAudioFile($file, $this->reader->read($path, $this->sidecars->cueSheet($libraryId, $file->absolutePath)));
    }

    /**
     * @param list<PreparedAudioFile>  $prepared
     * @param array<string, BookFacts> $described
     */
    private function file(Uuid $libraryId, array $prepared, array $described): FiledBooks
    {
        $folders = array_keys($described) |> (static fn (array $folders): array => array_map(strval(...), $folders));
        $leftPaths = $this->leftPaths($libraryId, $prepared, $folders);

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

    /**
     * The paths of stored files with the audio of a found one at which this audio is no longer:
     * nothing is there any more, other audio is, or the file answers to both names. While a folder may
     * only be disconnected, its files stay where they are and the found one is another copy.
     *
     * @param list<PreparedAudioFile> $prepared
     * @param list<string>            $folders  below the library's, whose missing files are recorded as such
     *
     * @return list<string>
     */
    private function leftPaths(Uuid $libraryId, array $prepared, array $folders): array
    {
        $paths = array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $prepared);
        $hashes = array_map(static fn (PreparedAudioFile $entry): string => $entry->file->hash, $prepared);
        $sameContents = $this->books->findFilesLike($libraryId, [], $hashes);
        $audioByHash = [];
        foreach ($sameContents as $file) {
            $audioByHash[$file->getHash()] = $file->getContents()->audioHash;
        }
        /** @var array<string, string> $audio by path */
        $audio = array_combine($paths, array_map(
            static fn (PreparedAudioFile $entry): ?string => $entry->read === null ? $audioByHash[$entry->file->hash] ?? null : $entry->read->contents->audioHash,
            $prepared,
        )) |> array_filter(...);

        $sameAudio = $this->books->findFilesLike($libraryId, [], $hashes, array_values($audio));
        $candidates = array_diff_key(self::byPath($sameAudio), array_fill_keys($paths, true));
        $beside = $this->books->findFilesInFolders($libraryId, $folders);
        $missing = $this->mediaFiles->markMissingUnavailable($libraryId, array_keys($candidates + self::byPath($beside)));
        $current = $this->mediaFiles->findAvailableHashesByPaths($libraryId, array_keys($candidates));

        $left = array_filter($candidates, function (AudiobookFile $file, string $path) use ($libraryId, $missing, $current, $audio): bool {
            if (array_key_exists($path, $missing)) {
                return $missing[$path] === null;
            }
            if (($current[$path] ?? $file->getHash()) !== $file->getHash()) {
                return $this->audioAt($libraryId, $path, $current[$path]) !== $file->getContents()->audioHash;
            }

            return array_any(
                array_keys($audio, $file->getContents()->audioHash, true),
                fn (string $newPath): bool => $this->mediaFiles->answersToOldName($libraryId, $path, $newPath),
            );
        }, ARRAY_FILTER_USE_BOTH);

        return array_keys($left);
    }

    /**
     * @param list<AudiobookFile> $files
     *
     * @return array<string, AudiobookFile> without those that have no path
     */
    private static function byPath(array $files): array
    {
        $byPath = [];
        foreach ($files as $file) {
            if ($file->getPath() !== null) {
                $byPath[$file->getPath()] = $file;
            }
        }

        return $byPath;
    }

    /** The digest of the audio of a file that the message does not bring. */
    private function audioAt(Uuid $libraryId, string $path, string $hash): ?string
    {
        $stored = $this->books->findFilesLike($libraryId, [], [$hash])[0] ?? null;
        $realPath = $stored === null ? $this->mediaFiles->realPath($libraryId, $path) : null;

        return $stored !== null ? $stored->getContents()->audioHash : ($realPath === null ? null : $this->reader->audioHash($realPath));
    }
}

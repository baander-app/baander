<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\Port\AudioFileReaderInterface;
use App\SpokenAudio\Domain\Model\StoredAudio;
use App\SpokenAudio\Domain\Repository\StoredAudioRepositoryInterface;
use Generator;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/** What an import finds out about audio files before the transaction that files them, because reading an hour of audio takes about a second. */
final readonly class AudioPreparation
{
    /**
     * The chapters that one transaction files. A message has up to 100 files, and a crafted one states 10,000
     * chapters; those of all files together would exceed the memory of a worker.
     */
    public const int CHAPTERS_AT_ONCE = 20_000;

    public function __construct(
        private AudioFileReaderInterface $reader,
        private LibraryMediaFilesInterface $mediaFiles,
        private LoggerInterface $logger,
    ) {}

    /**
     * Reads the files that have to be read, and gives them out in portions that memory can hold.
     *
     * @param list<DiscoveredFile>                       $files
     * @param callable(DiscoveredFile): bool             $isRead   false for a file whose contents a stored one has
     * @param callable(DiscoveredFile): ?string          $cueSheet
     * @param list<array{path: string, error: string}>   $failures gets the files that could not be read
     *
     * @return Generator<int, non-empty-list<PreparedAudioFile>>
     */
    public function portions(Uuid $libraryId, array $files, callable $isRead, callable $cueSheet, array &$failures): Generator
    {
        $portion = [];
        $chapters = 0;
        foreach ($files as $file) {
            try {
                $entry = $isRead($file) ? $this->read($libraryId, $file, $cueSheet($file)) : new PreparedAudioFile($file);
            } catch (Throwable $failure) {
                $this->logger->warning('Failed to read a file of an audiobook or podcast library', ['path' => $file->absolutePath, 'exception' => $failure]);
                $failures[] = ['path' => $file->absolutePath, 'error' => $failure->getMessage()];
                continue;
            }
            $portion[] = $entry;
            $chapters += count($entry->read->chapters ?? []);
            if ($chapters >= self::CHAPTERS_AT_ONCE) {
                yield $portion;
                $portion = [];
                $chapters = 0;
            }
        }
        if ($portion !== []) {
            yield $portion;
        }
    }

    /**
     * The files that a title plays from, by path.
     *
     * @param StoredAudioRepositoryInterface<StoredAudio> $repository
     * @param list<DiscoveredFile>                        $files
     *
     * @return array<string, DiscoveredFile>
     */
    public static function titled(Uuid $libraryId, StoredAudioRepositoryInterface $repository, array $files): array
    {
        $byPath = array_column($files, null, 'absolutePath');
        $known = $repository->findFilesLike($libraryId, array_keys($byPath), array_column($files, 'hash'));
        $paths = array_map(static fn (StoredAudio $file): ?string => $file->getPath(), $known);
        $hashes = array_map(static fn (StoredAudio $file): string => $file->getHash(), $known);

        return array_filter(
            $byPath,
            static fn (DiscoveredFile $file): bool => in_array($file->absolutePath, $paths, true) || in_array($file->hash, $hashes, true),
        );
    }

    /** @throws RuntimeException */
    public function read(Uuid $libraryId, DiscoveredFile $file, ?string $cueSheet): PreparedAudioFile
    {
        $path = $this->mediaFiles->realPath($libraryId, $file->absolutePath) ?? throw new RuntimeException('The file left the folder of its library.');

        return new PreparedAudioFile($file, $this->reader->read($path, $cueSheet));
    }

    /**
     * @param StoredAudioRepositoryInterface<StoredAudio> $repository
     * @param list<DiscoveredFile>                        $files
     *
     * @return array<string, true> A file that could not be read is not among them: the server may have learned to since.
     */
    public function hashesOfReadableFiles(Uuid $libraryId, StoredAudioRepositoryInterface $repository, array $files): array
    {
        $hashes = [];
        foreach ($repository->findFilesLike($libraryId, [], array_column($files, 'hash')) as $file) {
            if ($file->getContents()->isReadable()) {
                $hashes[$file->getHash()] = true;
            }
        }

        return $hashes;
    }

    /**
     * The paths of stored files with the audio of a found one at which this audio is no longer:
     * nothing is there any more, other audio is, or the file answers to both names. While a folder may
     * only be disconnected, its files stay where they are and the found one is another copy.
     *
     * @param StoredAudioRepositoryInterface<StoredAudio> $repository
     * @param list<PreparedAudioFile>                     $prepared
     * @param list<StoredAudio>                           $beside     further files whose absence is recorded
     *
     * @return list<string>
     */
    public function leftPaths(Uuid $libraryId, StoredAudioRepositoryInterface $repository, array $prepared, array $beside = []): array
    {
        $paths = array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $prepared);
        $hashes = array_map(static fn (PreparedAudioFile $entry): string => $entry->file->hash, $prepared);
        $audioByHash = [];
        foreach ($repository->findFilesLike($libraryId, [], $hashes) as $file) {
            $audioByHash[$file->getHash()] = $file->getContents()->audioHash;
        }
        /** @var array<string, string> $audio by path */
        $audio = array_combine($paths, array_map(
            static fn (PreparedAudioFile $entry): ?string => $entry->read === null ? $audioByHash[$entry->file->hash] ?? null : $entry->read->contents->audioHash,
            $prepared,
        )) |> array_filter(...);

        $sameAudio = $repository->findFilesLike($libraryId, [], $hashes, array_values($audio));
        $candidates = array_diff_key(self::byPath($sameAudio), array_fill_keys($paths, true));
        $missing = $this->mediaFiles->markMissingUnavailable($libraryId, array_keys($candidates + self::byPath($beside)));
        $current = $this->mediaFiles->findAvailableHashesByPaths($libraryId, array_keys($candidates));

        $left = array_filter($candidates, function (StoredAudio $file, string $path) use ($libraryId, $repository, $missing, $current, $audio): bool {
            if (array_key_exists($path, $missing)) {
                return $missing[$path] === null;
            }
            if (($current[$path] ?? $file->getHash()) !== $file->getHash()) {
                return $this->audioAt($libraryId, $repository, $path, $current[$path]) !== $file->getContents()->audioHash;
            }

            return array_any(
                array_keys($audio, $file->getContents()->audioHash, true),
                fn (string $newPath): bool => $this->mediaFiles->answersToOldName($libraryId, $path, $newPath),
            );
        }, ARRAY_FILTER_USE_BOTH);

        return array_keys($left);
    }

    /**
     * The digest of the audio of a file that the message does not bring.
     *
     * @param StoredAudioRepositoryInterface<StoredAudio> $repository
     */
    private function audioAt(Uuid $libraryId, StoredAudioRepositoryInterface $repository, string $path, string $hash): ?string
    {
        $stored = $repository->findFilesLike($libraryId, [], [$hash])[0] ?? null;
        $realPath = $stored === null ? $this->mediaFiles->realPath($libraryId, $path) : null;

        return $stored !== null ? $stored->getContents()->audioHash : ($realPath === null ? null : $this->reader->audioHash($realPath));
    }

    /**
     * @param list<StoredAudio> $files
     *
     * @return array<string, StoredAudio> without those that have no path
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
}

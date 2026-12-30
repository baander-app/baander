<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\PreparedAudioFile;
use App\SpokenAudio\Application\DTO\RecognizedFiles;
use App\SpokenAudio\Domain\Model\StoredAudio;
use App\SpokenAudio\Domain\Repository\StoredAudioRepositoryInterface;
use App\SpokenAudio\Domain\Service\FileMatching;
use App\SpokenAudio\Domain\ValueObject\FoundAudio;

/** Finds out which stored file each found one is, and where the stored ones went whose paths others took. */
final readonly class FileRecognition
{
    public function __construct(
        private LibraryMediaFilesInterface $mediaFiles,
        private FileMatching $matching,
    ) {}

    /**
     * Runs in the transaction that holds the library's lock.
     *
     * @template T of StoredAudio
     *
     * @param StoredAudioRepositoryInterface<T>     $repository
     * @param list<PreparedAudioFile>               $entries
     * @param list<string>                          $leftPaths the paths of stored files with the same audio at which it is no longer
     * @param FilesAtWork<T>                        $files     gets the stored files that this looks at
     * @param callable(T, PreparedAudioFile): bool  $isOther   whether the tags of a found file name another title than the stored one at its path
     *
     * @return RecognizedFiles<T>
     */
    public function recognize(
        Uuid $libraryId,
        StoredAudioRepositoryInterface $repository,
        array $entries,
        array $leftPaths,
        FilesAtWork $files,
        callable $isOther,
    ): RecognizedFiles {
        $stored = $repository->findFilesLike(
            $libraryId,
            array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $entries),
            array_map(static fn (PreparedAudioFile $entry): string => $entry->file->hash, $entries),
            PreparedAudioFile::audioHashes($entries),
        );
        $files->load($stored);
        $found = self::found($entries, $stored);
        $matches = $this->matching->match($found, $stored, [...$leftPaths, ...self::pathsWithOtherAudio($found, $stored)]);
        $matches += $this->resettle($libraryId, $repository, $entries, $matches, $files, $isOther);

        $byHash = [];
        foreach ($stored as $file) {
            $byHash[$file->getHash()] ??= $file;
        }
        $contents = $twins = $unread = [];
        foreach ($entries as $index => $entry) {
            $match = $matches[$index] ?? null;
            $twin = $match?->getHash() === $entry->file->hash ? $match : $byHash[$entry->file->hash] ?? null;
            if ($entry->read !== null) {
                $contents[$index] = $entry->read->contents;
            } elseif ($twin !== null) {
                $contents[$index] = $twin->getContents();
                $twins[$index] = $twin;
            } else {
                $unread[] = $entry->file->absolutePath;
            }
        }

        return new RecognizedFiles($matches, $contents, $twins, $unread);
    }

    /**
     * @param list<PreparedAudioFile> $entries
     * @param list<StoredAudio>       $stored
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
     * @param list<FoundAudio>  $found
     * @param list<StoredAudio> $stored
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
     * title. Else it is kept without a path: tags that changed together with the name changed its digest
     * too, and the import that brings its audio then finds it.
     *
     * @template T of StoredAudio
     *
     * @param StoredAudioRepositoryInterface<T>    $repository
     * @param list<PreparedAudioFile>              $entries
     * @param array<int, T>                        $matches by the index of the found file
     * @param FilesAtWork<T>                       $files
     * @param callable(T, PreparedAudioFile): bool $isOther
     *
     * @return array<int, T> further matches
     */
    private function resettle(
        Uuid $libraryId,
        StoredAudioRepositoryInterface $repository,
        array $entries,
        array $matches,
        FilesAtWork $files,
        callable $isOther,
    ): array {
        $indexes = array_flip(array_map(static fn (PreparedAudioFile $entry): string => $entry->file->absolutePath, $entries));
        $settled = array_map(static fn (StoredAudio $file): string => $file->getId()->toString(), $matches) |> array_flip(...);
        $displaced = array_filter(
            $files->all(),
            static fn (StoredAudio $file): bool => isset($indexes[$file->getPath() ?? '']) && !isset($settled[$file->getId()->toString()]),
        ) |> array_values(...);

        $further = [];
        while ($displaced !== []) {
            $file = array_shift($displaced);
            $settled[$file->getId()->toString()] = true;
            $formerPath = (string) $file->getPath();
            $rootLength = strlen($formerPath) - strlen($file->getRelativePath());
            $root = substr($formerPath, 0, $rootLength);
            $paths = array_filter(
                $this->mediaFiles->findAvailablePathsByHash($libraryId, $file->getHash()),
                static fn (string $path): bool => !isset($indexes[$path]) && str_starts_with($path, $root),
            );
            $holders = $repository->findFilesLike($libraryId, array_values($paths));
            $files->load($holders);
            $path = array_find($paths, static fn (string $path): bool => $files->atPath($path)?->getHash() !== $file->getHash());
            if ($path !== null) {
                $holder = $files->atPath($path);
                $holderId = $holder?->getId()->toString();
                if ($holder !== null && !isset($settled[$holderId])) {
                    $displaced[] = $holder;
                }
                $file->relocate($path, substr($path, $rootLength));
                $files->markChanged($file);
                continue;
            }

            $index = $indexes[$formerPath] ?? null;
            if ($index !== null && !isset($matches[$index]) && self::isNewAudio($entries[$index], $files) && !$isOther($file, $entries[$index])) {
                $further[$index] = $file;
            } else {
                $file->losePath();
                $files->markChanged($file);
            }
        }

        return $further;
    }

    /**
     * @template T of StoredAudio
     *
     * @param FilesAtWork<T> $files
     */
    private static function isNewAudio(PreparedAudioFile $entry, FilesAtWork $files): bool
    {
        $hash = $entry->read?->contents->audioHash;

        return $entry->read !== null
            && ($hash === null || !array_any($files->all(), static fn (StoredAudio $known): bool => $known->getContents()->audioHash === $hash));
    }
}

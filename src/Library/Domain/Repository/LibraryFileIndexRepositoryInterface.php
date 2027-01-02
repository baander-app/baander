<?php

declare(strict_types=1);

namespace App\Library\Domain\Repository;

use App\Shared\Domain\Model\Uuid;

interface LibraryFileIndexRepositoryInterface
{
    /**
     * Files for one transaction that changes what members see: it also looks up everyone whom the change concerns, and
     * holds its locks for about 100 ms with this many songs.
     */
    public const int PATHS_PER_TRANSACTION = 250;

    /**
     * @param list<string> $paths
     * @return array<string, string> Available path-to-hash observations; missing rows are omitted.
     */
    public function findAvailableHashesByPaths(Uuid $libraryId, array $paths): array;

    /**
     * Requires an active transaction and holds available observations through its end.
     *
     * @param list<string> $paths
     * @return array<string, string>
     */
    public function lockAvailableHashesByPathsForImport(Uuid $libraryId, array $paths): array;

    /**
     * @return array<string, string> path => hash map for available indexed files in the library
     */
    public function findAvailableIndexPathMapByLibrary(Uuid $libraryId): array;

    /** @return list<string> in the order of paths */
    public function findAvailablePathsByHash(Uuid $libraryId, string $hash): array;

    /** @return list<int> the sizes in bytes of the available indexed files, each once */
    public function findAvailableSizesByLibrary(Uuid $libraryId): array;

    /** @return list<string> All known paths, including unavailable sources. */
    public function findIndexedPathsByLibrary(Uuid $libraryId): array;

    /**
     * Last observed availability; a path without an index row is false.
     *
     * @param list<string> $paths
     * @return array<string, bool> One entry for every distinct requested path.
     */
    public function findAvailabilityByPaths(Uuid $libraryId, array $paths): array;

    /**
     * Retain the indexed paths and their metadata, marking their sources unavailable.
     * Uses the caller's connection and participates in its transaction when one is open. Without one,
     * PATHS_PER_TRANSACTION files commit at a time.
     *
     * @param list<string> $paths
     */
    public function markUnavailableByPaths(Uuid $libraryId, array $paths): void;

    /** @return list<string> the paths a scan publishes now although their content is unchanged, because their import never succeeded */
    public function findPathsDueForImport(Uuid $libraryId): array;

    /**
     * Records that these files need no further import. A path that holds other content by now is left
     * alone, because a scan published that content since. Outside a transaction, PATHS_PER_TRANSACTION
     * files commit at a time.
     *
     * @param array<string, string> $hashes the hash of each file by its path
     */
    public function recordImports(Uuid $libraryId, array $hashes): void;

    /**
     * Records that the import of these files failed for good, except those that were imported all the
     * same. The next scan publishes them again, until several imports of the same content failed. All of
     * them count or none does, so a delivery that is repeated after an error counts no file twice.
     *
     * @param array<string, string> $hashes the hash of each file by its path
     */
    public function recordFailedImports(Uuid $libraryId, array $hashes): void;

    /**
     * Upsert a file index entry and mark its source available. The caller publishes the file: unless
     * its import is recorded within a day, a scan publishes it again.
     *
     * @param bool $isPublished false for a file that is published later: if that never happens, the next scan publishes it
     */
    public function upsert(Uuid $libraryId, string $path, string $hash, int $size, string $extension, int $modifiedAt, bool $isPublished = true): void;

    /**
     * Remove a file index entry by path.
     */
    public function removeByPath(Uuid $libraryId, string $path): void;

    /**
     * Remove the file index entries of these paths, on the caller's connection and in its
     * transaction when one is open.
     *
     * @param list<string> $paths
     */
    public function removeByPaths(Uuid $libraryId, array $paths): void;

    /** Deletes some rows of the library and answers whether there were any. */
    public function deleteSome(Uuid $libraryId, int $most): bool;
}

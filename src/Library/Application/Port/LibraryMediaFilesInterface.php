<?php

declare(strict_types=1);

namespace App\Library\Application\Port;

use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;

/**
 * Deletes the audio files of catalog entries that are being deleted, confined to their library's
 * root, so the API and the console share one guard. A delete with files calls it in this order:
 *
 *     $claim = $files->claim($libraryId);                                // before anything else
 *     try {
 *         $deletion = $files->prepareDeletion($claim, $paths);
 *         $transaction->run(function () use ($files, $deletion): void {
 *             // ... delete the catalog rows ...
 *             $files->deleteIndexRows($deletion);                        // inside the same transaction
 *         });
 *         $result = $files->deleteFiles($claim, $deletion);              // after the commit
 *     } finally {
 *         $files->release($claim);                                       // also when anything failed
 *     }
 *
 * The claim holds the library for the whole delete, so no scan indexes the files it removes; it
 * leaves the library's scan status and last scan time alone. The preparation refuses the whole
 * request before anything changes. With the index rows gone, a file the deletion leaves on disk,
 * or one a crash after the commit leaves, reads as new to the next incremental scan and is
 * imported again. A path is the absolute path the scanner stored.
 */
interface LibraryMediaFilesInterface
{
    /**
     * @param list<string> $paths
     * @return array<string, string> Available path-to-hash observations; missing rows are omitted.
     */
    public function findAvailableHashesByPaths(Uuid $libraryId, array $paths): array;

    /** @return list<string> the paths at which the last scan found a file with these contents */
    public function findAvailablePathsByHash(Uuid $libraryId, string $hash): array;

    /**
     * Requires an active transaction and holds available observations through its end.
     *
     * @param list<string> $paths
     * @return array<string, string>
     */
    public function lockAvailableHashesByPathsForImport(Uuid $libraryId, array $paths): array;

    /**
     * Checks each path and whether a scan or another delete with files holds the library, and
     * changes nothing; a preview shows the verdicts, and a delete refuses what this reports.
     *
     * @param list<string> $paths
     *
     * @throws NotFoundException when no library has the ID
     */
    public function inspect(Uuid $libraryId, array $paths): LibraryMediaFileInspection;

    /**
     * Whether a delete with files holds a live claim on the library. An import of files the
     * scanner found waits while one does, since it could import a file the delete is about to
     * unlink. False for an unknown library.
     */
    public function isHeldByDelete(Uuid $libraryId): bool;

    /**
     * Answers as isHeldByDelete() does, inside the caller's transaction, which must be open, and
     * keeps a delete with files from claiming the library until that transaction ends. An import
     * that writes songs in the same transaction only when this returns false never writes a song
     * that such a delete misses, or one whose file it is about to unlink: the delete's claim
     * waits for the write to commit, and a write after the claim sees it.
     */
    public function isHeldByDeleteForImport(Uuid $libraryId): bool;

    /**
     * The paths at which no file exists now, a symlink points to nothing, or the file resolves
     * outside the library root. An import skips all of them. Where the storage confirms the
     * absence, the retained file-index row is marked unavailable, so a file that returns unchanged
     * is published again by the next incremental scan. The other rows stay as they are, because
     * the drive may only be disconnected.
     *
     * @param list<string> $paths absolute paths, as the scanner stored them
     *
     * @return array<string, string|null> each missing path in request order, with the folder that is
     *                                    missing, empty or unreadable and so leaves the file in doubt,
     *                                    or null when the absence is confirmed
     */
    public function markMissingUnavailable(Uuid $libraryId, array $paths): array;

    /**
     * Marks the retained file-index rows of files unavailable without looking at the files: those
     * an import refused although they exist, so playback refuses what was imported from them
     * before, and missing ones no title was imported from. The next incremental scan publishes
     * them again.
     *
     * @param list<string> $paths absolute paths, as the scanner stored them
     */
    public function markUnavailable(Uuid $libraryId, array $paths): void;

    /**
     * Records that these files need no further import, whether a title came of each or not. A scan
     * publishes a file again when this is not recorded within a day, so an import that got lost is
     * repeated.
     *
     * @param array<string, string> $hashes the hash that was imported, by path
     */
    public function recordImports(Uuid $libraryId, array $hashes): void;

    /**
     * Records that the import of these files failed for good. The next scan publishes those not
     * recorded as imported again although their content is unchanged, until several imports of the
     * same content failed.
     *
     * @param array<string, string> $hashes the hash that was to be imported, by path
     */
    public function recordFailedImports(Uuid $libraryId, array $hashes): void;

    /**
     * Whether a file got another name and its old one still leads to it: on a drive that ignores letter
     * case, or through a link that stands where its folder was. A scan finds nothing at the old path.
     */
    public function answersToOldName(Uuid $libraryId, string $oldPath, string $newPath): bool;

    /** The real path of a file, or null unless it lies inside the library's root. */
    public function realPath(Uuid $libraryId, string $path): ?string;

    /**
     * The contents of a file beside a library's media, such as a lyrics sidecar, or null unless
     * the path resolves inside the library root to a regular file of at most $maxBytes. A
     * symlink is followed only while its target stays inside the root.
     *
     * @param positive-int $maxBytes
     */
    public function readSidecar(Uuid $libraryId, string $path, int $maxBytes): ?string;

    /**
     * Claims the library for a delete with files, with a lease that deleteFiles() renews. A claim
     * whose holder stopped renewing it has lapsed and is taken over; a lapsed scan claim belonged
     * to a scan that died, which is marked failed. It first waits for the import writes in flight
     * on the library (see isHeldByDeleteForImport()) to commit, so the catalog rows a caller
     * reads after the claim include every song an import wrote.
     *
     * @throws NotFoundException when no library has the ID
     * @throws ConflictException when a scan or another delete with files holds a live claim on the
     *                           library (reason `library_busy`, with the holder's kind)
     */
    public function claim(Uuid $libraryId): LibraryMediaFileClaim;

    /**
     * Checks the paths as inspect() does, under the delete's own claim, and refuses the whole
     * request when any check fails.
     *
     * @param list<string> $paths
     *
     * @return LibraryMediaFileInspection a deletion that deleteIndexRows() and deleteFiles() carry out
     *
     * @throws NotFoundException     when the library is gone
     * @throws ConflictException     when the library root is not an existing directory (unmounted
     *                               storage), every requested file is missing (reason
     *                               `all_files_missing`; a request without paths is not refused
     *                               for it), or the server cannot write a directory that holds
     *                               one of the files
     * @throws InvalidInputException when a path, or the file a symlink at it points to, lies outside the library root
     */
    public function prepareDeletion(LibraryMediaFileClaim $claim, array $paths): LibraryMediaFileInspection;

    /**
     * Deletes the file index rows of every path of the deletion, on the connection and in the
     * transaction of the caller, which must have begun one.
     */
    public function deleteIndexRows(LibraryMediaFileInspection $deletion): void;

    /**
     * After the commit, renews the claim, checks each file again and unlinks it. A symlink is
     * removed as a link and its target is kept. A file that now resolves outside the root, or
     * cannot be unlinked, is reported as left; so is every file not yet unlinked when the claim
     * turns out lost to another holder, which happens only after the delete went longer than its
     * lease without renewing it.
     */
    public function deleteFiles(LibraryMediaFileClaim $claim, LibraryMediaFileInspection $deletion): LibraryMediaFileDeletionResult;

    /**
     * Ends the claim. Does nothing when it already ended or another holder took it over. A
     * failure to end it is retried once, then logged rather than thrown, so that it never hides
     * the outcome of the delete; the claim then lapses with its lease.
     */
    public function release(LibraryMediaFileClaim $claim): void;
}

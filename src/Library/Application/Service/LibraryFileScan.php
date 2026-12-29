<?php

declare(strict_types=1);

namespace App\Library\Application\Service;

use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\ScanResult;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\OpenedFile;
use Closure;
use Psr\Log\LoggerInterface;

/**
 * Hashes the files a scanner selected from a directory scan, one directory at a time, or several that
 * the scanner wants to be imported together. A directory
 * with new or changed files commits its index updates and the callback's durable event capture
 * together. The callback must use the same transaction and must not send to an external transport.
 * Capture failure rolls back the directory so a later scan can retry it. A cancelled scan stops
 * before its next directory. Each file renews the lease, and each write transaction checks ownership
 * before changing the index or outbox. A known file the scan did not see becomes unavailable only
 * when the storage confirms that the file is gone; otherwise the result names the folder that is
 * missing, empty or cannot be read.
 */
final readonly class LibraryFileScan
{
    public function __construct(
        private LibraryFileIndexRepositoryInterface $fileIndex,
        private MissingFileReconciliation $missingFiles,
        private LoggerInterface $logger,
        private JobCancellationCheckpointInterface $cancellation,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @param DirectoryScan<MediaFile|DiscCandidate>               $scan
     * @param array<MediaFile>                                     $files            the scan's files that belong to the library
     * @param (Closure(string, array<DiscoveredFile>): void)|null  $publishDirectory
     * @param list<string>                                         $knownDiscs       the paths of the available disc backups
     * @param positive-int|null                                    $filesPerMessage  a directory with more files is published in parts of this size
     * @param (Closure(string): string)|null                       $messageFolder    names the folder, below the library's, with whose files those of a folder are published
     *
     * @throws JobCancelledException           when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException   when another scan took the claim over
     * @throws LibraryRootUnavailableException when the library's folder holds nothing the library knows
     */
    public function run(
        Library $library,
        DirectoryScan $scan,
        array $files,
        bool $rescan,
        ?Closure $publishDirectory,
        ?LibraryScanLease $lease,
        array $knownDiscs = [],
        ?int $filesPerMessage = null,
        ?Closure $messageFolder = null,
    ): ScanResult {
        // Full rescans still reconcile every path that was available.
        $availableHashes = $this->fileIndex->findAvailableIndexPathMapByLibrary($library->getId());
        $this->missingFiles->assertKnownFilesRemain($library, $scan, $availableHashes, $knownDiscs, $lease);
        $unchangedHashes = $rescan ? [] : array_diff_key(
            $availableHashes,
            array_fill_keys($this->fileIndex->findPathsDueForImport($library->getId()), true),
        );

        $filesByDirectory = [];
        foreach ($files as $file) {
            $filesByDirectory[self::directory($file, $messageFolder)][] = $file;
        }

        $directories = [];
        $seenPaths = [];
        $unreadPaths = [];
        foreach ($filesByDirectory as $directory => $directoryFiles) {
            // Hashing reads every file, so a cancelled job stops before its next directory.
            $this->cancellation->check();
            $lease?->renew();

            $discovered = [];
            foreach ($directoryFiles as $file) {
                $path = $file->getAbsolutePath();
                $seenPaths[$path] = true;
                $hash = OpenedFile::inside($scan->root, $path)?->hash('xxh3');
                $lease?->renew();
                if ($hash === null) {
                    $this->logger->warning('Failed to hash file', ['path' => $path]);
                    $unreadPaths[] = $path;
                } elseif (($unchangedHashes[$path] ?? null) !== $hash) {
                    $discovered[] = self::discovered($file, $hash);
                }
            }
            if ($discovered !== []) {
                foreach ($filesPerMessage === null ? [$discovered] : array_chunk($discovered, $filesPerMessage) as $part) {
                    $this->publish($library, (string) $directory, $part, $publishDirectory, $lease);
                }
                $directories[$directory] = $discovered;
            }
        }

        // A complete scan records absence without discarding the previous observations.
        $unseenPaths = array_keys(array_diff_key($availableHashes, $seenPaths));
        $foldersInDoubt = $this->missingFiles->reconcile($library, $scan, $unseenPaths, $unreadPaths, $lease);
        $processed = array_sum(array_map(count(...), $directories));

        return new ScanResult(
            filesDiscovered: count($files),
            filesProcessed: $processed,
            filesSkipped: count($files) - $processed,
            directories: $directories,
            unjudgedFolders: [...$scan->unreadableFolders, ...$foldersInDoubt] |> array_unique(...) |> array_values(...),
        );
    }

    /**
     * @param non-empty-list<DiscoveredFile>                      $files
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     */
    private function publish(Library $library, string $directory, array $files, ?Closure $publishDirectory, ?LibraryScanLease $lease): void
    {
        $this->transaction->run(function () use ($library, $directory, $files, $publishDirectory, $lease): void {
            $lease?->guardWrite();
            $ordered = $files;
            usort($ordered, static fn (DiscoveredFile $a, DiscoveredFile $b): int => strcmp($a->absolutePath, $b->absolutePath));
            foreach ($ordered as $file) {
                $this->fileIndex->upsert(
                    $library->getId(),
                    $file->absolutePath,
                    $file->hash,
                    $file->size,
                    $file->extension,
                    $file->modifiedAt,
                );
            }
            $publishDirectory?->__invoke($directory, $files);
        });
    }

    /** @param (Closure(string): string)|null $messageFolder */
    private static function directory(MediaFile $file, ?Closure $messageFolder): string
    {
        if ($messageFolder === null) {
            return dirname($file->getAbsolutePath());
        }
        $root = substr($file->getAbsolutePath(), 0, -strlen($file->getRelativePath()) - 1);
        $folder = dirname($file->getRelativePath());

        return rtrim($root . '/' . $messageFolder($folder === '.' ? '' : $folder), '/');
    }

    private static function discovered(MediaFile $file, string $hash): DiscoveredFile
    {
        return new DiscoveredFile(
            absolutePath: $file->getAbsolutePath(),
            relativePath: $file->getRelativePath(),
            extension: $file->getExtension(),
            size: $file->getSize(),
            modifiedAt: $file->getModifiedAt(),
            hash: $hash,
        );
    }
}

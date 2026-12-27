<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Application\Service\MissingFileReconciliation;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Application\DTO\MediaFile;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\OpenedFile;
use Closure;
use Psr\Log\LoggerInterface;

final class MusicScanner
{
    private readonly MissingFileReconciliation $missingFiles;

    public function __construct(
        private readonly DirectoryScannerPortInterface $directoryScanner,
        private readonly LibraryFileIndexRepositoryInterface $fileIndexRepository,
        private readonly LoggerInterface $logger,
        private readonly JobCancellationCheckpointInterface $cancellation,
        private readonly TransactionPortInterface $transaction,
    ) {
        $this->missingFiles = new MissingFileReconciliation($directoryScanner, $fileIndexRepository, $cancellation, $transaction);
    }

    /**
     * Hashes the library's audio files one directory (album) at a time. A directory with new
     * or changed files commits its index updates and the callback's durable event capture
     * together. The callback must use the same transaction and must not send to an external
     * transport. Capture failure rolls back the directory so a later scan can retry it.
     * A cancelled scan stops before its next directory. Lease renewal retains its existing
     * cadence; each write transaction checks ownership before changing the index or outbox.
     * A known file it did not see becomes unavailable only when the storage confirms that the file
     * is gone; otherwise the result names the folder that is missing, empty or cannot be read.
     *
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     *
     * @throws JobCancelledException           when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException   when another scan took the claim over
     * @throws LibraryRootUnavailableException when the library's folder is missing, empty, cannot be read or holds nothing the library knows
     */
    public function scan(Library $library, bool $rescan = false, ?Closure $publishDirectory = null, ?LibraryScanLease $lease = null): ScanResult
    {
        $filesProcessed = 0;
        $filesSkipped = 0;

        $scan = $this->directoryScanner->scan($library->getPath());
        $lease?->renew();
        $this->missingFiles->assertRootListed(
            $library,
            $scan,
            fn (): bool => $this->fileIndexRepository->findIndexedPathsByLibrary($library->getId()) !== [],
        );
        $audioFiles = array_filter($scan->sources, fn (MediaFile $f) => $f->isAudio());
        $filesDiscovered = count($audioFiles);

        $this->logger->info('Starting library scan', [
            'library_id' => $library->getId()->toString(),
            'library_name' => $library->getName(),
            'path' => $library->getPath()->toString(),
            'total_files' => $filesDiscovered,
            'rescan' => $rescan,
        ]);

        // Full rescans still reconcile every path that was available.
        $availableHashes = $this->fileIndexRepository->findAvailableIndexPathMapByLibrary($library->getId());
        $this->missingFiles->assertKnownFilesRemain($library, $scan, $availableHashes, [], $lease);
        $indexMap = $rescan ? [] : array_diff_key(
            $availableHashes,
            array_fill_keys($this->fileIndexRepository->findPathsDueForImport($library->getId()), true),
        );

        // Group files by parent directory (album grouping)
        $filesByDirectory = [];
        foreach ($audioFiles as $file) {
            $filesByDirectory[dirname($file->getAbsolutePath())][] = $file;
        }

        $directories = [];
        $seenPaths = [];
        $unreadPaths = [];
        foreach ($filesByDirectory as $dir => $files) {
            // Hashing reads every file, so a cancelled job stops before its next directory.
            $this->cancellation->check();
            $lease?->renew();

            $discoveredFiles = [];
            foreach ($files as $file) {
                $seenPaths[$file->getAbsolutePath()] = true;
                $hash = OpenedFile::inside($scan->root, $file->getAbsolutePath())?->hash('xxh3');
                $lease?->renew();
                if ($hash === null) {
                    $this->logger->warning('Failed to hash file', ['path' => $file->getAbsolutePath()]);
                    $filesSkipped++;
                    $unreadPaths[] = $file->getAbsolutePath();
                    continue;
                }
                // Check if file is new or changed
                $existingHash = $indexMap[$file->getAbsolutePath()] ?? null;
                if ($existingHash !== null && $existingHash === $hash && !$rescan) {
                    // Unchanged file — skip
                    $filesSkipped++;
                    continue;
                }

                $discoveredFiles[] = new DiscoveredFile(
                    absolutePath: $file->getAbsolutePath(),
                    relativePath: $file->getRelativePath(),
                    extension: $file->getExtension(),
                    size: $file->getSize(),
                    modifiedAt: $file->getModifiedAt(),
                    hash: $hash,
                );
            }

            if ($discoveredFiles === []) {
                continue;
            }

            $this->transaction->run(function () use ($library, $dir, $discoveredFiles, $publishDirectory, $lease): void {
                $lease?->guardWrite();
                $orderedFiles = $discoveredFiles;
                usort($orderedFiles, static fn (DiscoveredFile $a, DiscoveredFile $b): int => strcmp($a->absolutePath, $b->absolutePath));
                foreach ($orderedFiles as $discoveredFile) {
                    $this->fileIndexRepository->upsert(
                        $library->getId(),
                        $discoveredFile->absolutePath,
                        $discoveredFile->hash,
                        $discoveredFile->size,
                        $discoveredFile->extension,
                        $discoveredFile->modifiedAt,
                    );
                }
                if ($publishDirectory !== null) {
                    $publishDirectory((string) $dir, $discoveredFiles);
                }
            });
            $directories[$dir] = $discoveredFiles;

            $filesProcessed += count($discoveredFiles);
        }

        // A complete scan records absence without discarding the previous observations.
        $unseenPaths = array_keys(array_diff_key($availableHashes, $seenPaths));
        $foldersInDoubt = $this->missingFiles->reconcile($library, $scan, $unseenPaths, $unreadPaths, $lease);

        $this->logger->info('Library scan completed', [
            'library_id' => $library->getId()->toString(),
            'library_name' => $library->getName(),
            'total_files' => $filesDiscovered,
            'files_processed' => $filesProcessed,
            'files_skipped' => $filesSkipped,
        ]);

        return new ScanResult(
            filesDiscovered: $filesDiscovered,
            filesProcessed: $filesProcessed,
            filesSkipped: $filesSkipped,
            directories: $directories,
            unjudgedFolders: [...$scan->unreadableFolders, ...$foldersInDoubt] |> array_unique(...) |> array_values(...),
        );
    }
}

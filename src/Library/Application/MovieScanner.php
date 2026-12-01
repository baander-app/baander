<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Transcode\Application\Port\DiscProbePortInterface;
use Closure;
use Psr\Log\LoggerInterface;

final class MovieScanner
{
    public function __construct(
        private readonly DirectoryScannerPortInterface $directoryScanner,
        private readonly LibraryFileIndexRepositoryInterface $fileIndexRepository,
        private readonly LoggerInterface $logger,
        private readonly JobCancellationCheckpointInterface $cancellation,
        private readonly TransactionPortInterface $transaction,
        private readonly DiscBackupObservationPortInterface $discBackups,
        private readonly DiscProbePortInterface $discProbe,
    ) {
    }

    /**
     * Hashes the library's video files and sidecars one directory at a time. A directory with new
     * or changed files commits its index updates and the callback's durable event capture
     * together. The callback must use the same transaction and must not send to an external
     * transport. Capture failure rolls back the directory so a later scan can retry it.
     * A cancelled scan stops before its next directory. Lease renewal retains its existing
     * cadence; each write transaction checks ownership before changing the index or outbox.
     * A movie library's disc backups are reconciled in one transaction at the end of a complete
     * scan, and the second callback captures each resulting observation in that transaction.
     *
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     * @param (Closure(DiscBackupObserved): void)|null            $publishDiscBackup
     *
     * @throws JobCancelledException         when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException when another scan took the claim over
     */
    public function scan(
        Library $library,
        bool $rescan = false,
        ?Closure $publishDirectory = null,
        ?LibraryScanLease $lease = null,
        ?Closure $publishDiscBackup = null,
    ): ScanResult
    {
        $filesProcessed = 0;
        $filesSkipped = 0;

        $checkpoint = static function () use ($lease): void {
            $lease?->renew();
        };
        $isMovieLibrary = $library->getType() === LibraryType::Movie;
        $sources = $isMovieLibrary
            ? $this->directoryScanner->scanSources($library->getPath(), $checkpoint, unreadableRootIsEmpty: true)
            : $this->directoryScanner->scan($library->getPath(), $checkpoint, unreadableRootIsEmpty: true);
        $lease?->renew();
        $videoAndSidecarFiles = [];
        $discCandidates = [];
        foreach ($sources as $source) {
            if ($source instanceof DiscCandidate) {
                $discCandidates[] = $source;
            } elseif ($source->isVideo() || $source->isVideoSidecar()) {
                $videoAndSidecarFiles[] = $source;
            }
        }
        $filesDiscovered = count($videoAndSidecarFiles);

        $this->logger->info('Starting video library scan', [
            'library' => $library->getSlug()->toString(),
            'type' => $library->getType()->value,
            'discovered' => $filesDiscovered,
            'disc_candidates' => count($discCandidates),
        ]);

        // Full rescans still reconcile every previously indexed path.
        $indexedPaths = $this->fileIndexRepository->findIndexedPathsByLibrary($library->getId());
        $indexMap = $rescan
            ? []
            : $this->fileIndexRepository->findAvailableIndexPathMapByLibrary($library->getId());

        $filesByDirectory = [];
        foreach ($videoAndSidecarFiles as $file) {
            $filesByDirectory[dirname($file->getAbsolutePath())][] = $file;
        }

        $directories = [];
        $seenPaths = [];
        foreach ($filesByDirectory as $dir => $files) {
            // Hashing reads every file, so a cancelled job stops before its next directory.
            $this->cancellation->check();
            $lease?->renew();

            $discoveredFiles = [];
            foreach ($files as $file) {
                $seenPaths[$file->getAbsolutePath()] = true;
                $hash = hash_file('xxh3', $file->getAbsolutePath());
                $lease?->renew();
                if ($hash === false) {
                    $this->logger->warning('Failed to hash file', ['path' => $file->getAbsolutePath()]);
                    $filesSkipped++;
                    continue;
                }
                $existingHash = $indexMap[$file->getAbsolutePath()] ?? null;
                if ($existingHash !== null && $existingHash === $hash && !$rescan) {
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
        $this->cancellation->check();
        $missingPaths = array_values(array_filter($indexedPaths, static fn (string $path): bool => !isset($seenPaths[$path])));
        foreach (array_chunk($missingPaths, 1000) as $paths) {
            $this->cancellation->check();
            $this->transaction->run(function () use ($library, $paths, $lease): void {
                $lease?->guardWrite();
                $this->fileIndexRepository->markUnavailableByPaths($library->getId(), $paths);
            });
        }

        if ($isMovieLibrary && ($discCandidates !== [] || $this->discBackups->hasPresent($library->getId()))) {
            $metadata = [];
            foreach ($discCandidates as $candidate) {
                $this->cancellation->check();
                $lease?->renew();
                $probe = $this->discProbe->probe(
                    $library->getPath()->toString(),
                    $candidate->relativePath,
                    match ($candidate->kind) {
                        DiscCandidateKind::DvdFolder => 'dvd',
                        DiscCandidateKind::BlurayFolder => 'bluray',
                        DiscCandidateKind::IsoImage => null,
                    },
                );
                if ($probe === null) {
                    $this->logger->warning('Unable to inspect disc backup', [
                        'library' => $library->getSlug()->toString(),
                        'relative_path' => $candidate->relativePath,
                    ]);
                    continue;
                }
                $metadata[$candidate->relativePath] = $probe;
            }
            $this->cancellation->check();
            $this->transaction->run(function () use ($library, $discCandidates, $metadata, $lease, $publishDiscBackup): void {
                $lease?->guardWrite();
                foreach ($this->discBackups->reconcile($library->getId(), $discCandidates, $metadata) as $observation) {
                    $publishDiscBackup?->__invoke($observation);
                }
            });
        }

        return new ScanResult(
            filesDiscovered: $filesDiscovered,
            filesProcessed: $filesProcessed,
            filesSkipped: $filesSkipped,
            directories: $directories,
        );
    }
}

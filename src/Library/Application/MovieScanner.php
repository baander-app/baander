<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\DTO\DirectoryScan;
use App\Library\Application\DTO\DiscCandidate;
use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Application\Service\MissingFileReconciliation;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\OpenedFile;
use App\Transcode\Application\Port\DiscProbePortInterface;
use Closure;
use Psr\Log\LoggerInterface;

final class MovieScanner
{
    private readonly MissingFileReconciliation $missingFiles;

    public function __construct(
        private readonly DirectoryScannerPortInterface $directoryScanner,
        private readonly LibraryFileIndexRepositoryInterface $fileIndexRepository,
        private readonly LoggerInterface $logger,
        private readonly JobCancellationCheckpointInterface $cancellation,
        private readonly TransactionPortInterface $transaction,
        private readonly DiscBackupObservationPortInterface $discBackups,
        private readonly DiscProbePortInterface $discProbe,
    ) {
        $this->missingFiles = new MissingFileReconciliation($directoryScanner, $fileIndexRepository, $cancellation, $transaction);
    }

    /**
     * Hashes the library's video files and sidecars one directory at a time. A directory with new
     * or changed files commits its index updates and the callback's durable event capture
     * together. The callback must use the same transaction and must not send to an external
     * transport. Capture failure rolls back the directory so a later scan can retry it.
     * A cancelled scan stops before its next directory. Lease renewal retains its existing
     * cadence; each write transaction checks ownership before changing the index or outbox.
     * A known file it did not see becomes unavailable only when the storage confirms that the file
     * is gone; otherwise the result names the folder that is missing, empty or cannot be read.
     * A movie library's disc backups are reconciled in one transaction at the end of a complete
     * scan, and the second callback captures each resulting observation in that transaction.
     *
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     * @param (Closure(DiscBackupObserved): void)|null            $publishDiscBackup
     *
     * @throws JobCancelledException           when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException   when another scan took the claim over
     * @throws LibraryRootUnavailableException when the library's folder is missing, empty, cannot be read or holds nothing the library knows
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
        $scan = $isMovieLibrary
            ? $this->directoryScanner->scanSources($library->getPath(), $checkpoint)
            : $this->directoryScanner->scan($library->getPath(), $checkpoint);
        $lease?->renew();
        $knownDiscs = $isMovieLibrary ? $this->discBackups->findKnownPaths($library->getId()) : [];
        $this->missingFiles->assertRootListed(
            $library,
            $scan,
            fn (): bool => $knownDiscs !== [] || $this->fileIndexRepository->findIndexedPathsByLibrary($library->getId()) !== [],
        );
        $videoAndSidecarFiles = [];
        $discCandidates = [];
        foreach ($scan->sources as $source) {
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

        // Full rescans still reconcile every path that was available.
        $availableHashes = $this->fileIndexRepository->findAvailableIndexPathMapByLibrary($library->getId());
        $availableDiscs = array_filter($knownDiscs) |> array_keys(...);
        $this->missingFiles->assertKnownFilesRemain(
            $library,
            $scan,
            $availableHashes,
            array_map(static fn (string $relativePath): string => self::discPath($scan, $relativePath), $availableDiscs),
            $lease,
        );
        $indexMap = $rescan ? [] : array_diff_key(
            $availableHashes,
            array_fill_keys($this->fileIndexRepository->findPathsDueForImport($library->getId()), true),
        );

        $filesByDirectory = [];
        foreach ($videoAndSidecarFiles as $file) {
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
        $unseenPaths = array_keys(array_diff_key($availableHashes, $seenPaths));
        $foldersInDoubt = $this->missingFiles->reconcile($library, $scan, $unseenPaths, $unreadPaths, $lease);

        if ($isMovieLibrary) {
            array_push($foldersInDoubt, ...$this->reconcileDiscs($library, $scan, $discCandidates, $availableDiscs, $publishDiscBackup, $lease));
        }

        return new ScanResult(
            filesDiscovered: $filesDiscovered,
            filesProcessed: $filesProcessed,
            filesSkipped: $filesSkipped,
            directories: $directories,
            unjudgedFolders: [...$scan->unreadableFolders, ...$foldersInDoubt] |> array_unique(...) |> array_values(...),
        );
    }

    /** @param DirectoryScan<MediaFile|DiscCandidate> $scan */
    private static function discPath(DirectoryScan $scan, string $relativePath): string
    {
        return $relativePath === '.' ? $scan->root : $scan->root . '/' . $relativePath;
    }

    /**
     * Inspects the disc backups the scan found and reconciles the library's observations with them.
     * A backup whose folder is in doubt keeps its last observation, also when the scan listed it but
     * can no longer read it.
     *
     * @param DirectoryScan<MediaFile|DiscCandidate>   $scan
     * @param list<DiscCandidate>                      $candidates
     * @param list<string>                             $present    the relative paths of the backups the last scan saw
     * @param (Closure(DiscBackupObserved): void)|null $publish
     *
     * @return list<string> the folders that left a backup in doubt
     */
    private function reconcileDiscs(
        Library $library,
        DirectoryScan $scan,
        array $candidates,
        array $present,
        ?Closure $publish,
        ?LibraryScanLease $lease,
    ): array {
        if ($candidates === [] && $present === []) {
            return [];
        }

        $metadata = [];
        $unread = [];
        foreach ($candidates as $candidate) {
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
                $unread[] = $candidate->relativePath;
                continue;
            }
            $metadata[$candidate->relativePath] = $probe;
        }
        $this->cancellation->check();

        $unseen = array_diff($present, array_map(static fn (DiscCandidate $candidate): string => $candidate->relativePath, $candidates));
        $absolute = static fn (string $relativePath): string => self::discPath($scan, $relativePath);
        [$gone, $inDoubt] = $this->missingFiles->judge($library, $scan, array_map($absolute, [...$unseen, ...$unread]));
        $kept = [
            ...array_filter($unseen, static fn (string $path): bool => !in_array($absolute($path), $gone, true)),
            ...array_filter($unread, static fn (string $path): bool => isset($inDoubt[$absolute($path)])),
        ];
        $judged = array_filter(
            $candidates,
            static fn (DiscCandidate $candidate): bool => !in_array($candidate->relativePath, $kept, true),
        ) |> array_values(...);

        $this->transaction->run(function () use ($library, $judged, $metadata, $kept, $lease, $publish): void {
            $lease?->guardWrite();
            foreach ($this->discBackups->reconcile($library->getId(), $judged, $metadata, $kept) as $observation) {
                $publish?->__invoke($observation);
            }
        });
        $folders = array_values(array_unique($inDoubt));
        MissingFileReconciliation::assertRootNotInDoubt($library, $folders);

        return $folders;
    }
}

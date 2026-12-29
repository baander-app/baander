<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Service\LibraryFileScan;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Application\Service\MissingFileReconciliation;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Library\Application\DTO\MediaFile;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Closure;
use Psr\Log\LoggerInterface;

final class MusicScanner
{
    private readonly MissingFileReconciliation $missingFiles;
    private readonly LibraryFileScan $fileScan;

    public function __construct(
        private readonly DirectoryScannerPortInterface $directoryScanner,
        private readonly LibraryFileIndexRepositoryInterface $fileIndexRepository,
        private readonly LoggerInterface $logger,
        JobCancellationCheckpointInterface $cancellation,
        TransactionPortInterface $transaction,
    ) {
        $this->missingFiles = new MissingFileReconciliation($directoryScanner, $fileIndexRepository, $cancellation, $transaction);
        $this->fileScan = new LibraryFileScan($fileIndexRepository, $this->missingFiles, $logger, $cancellation, $transaction);
    }

    /**
     * Scans the library's audio files; see LibraryFileScan.
     *
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     *
     * @throws JobCancelledException           when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException   when another scan took the claim over
     * @throws LibraryRootUnavailableException when the library's folder is missing, empty, cannot be read or holds nothing the library knows
     */
    public function scan(Library $library, bool $rescan = false, ?Closure $publishDirectory = null, ?LibraryScanLease $lease = null): ScanResult
    {
        $scan = $this->directoryScanner->scan($library->getPath());
        $lease?->renew();
        $this->missingFiles->assertRootListed(
            $library,
            $scan,
            fn (): bool => $this->fileIndexRepository->findIndexedPathsByLibrary($library->getId()) !== [],
        );
        $audioFiles = array_filter($scan->sources, fn (MediaFile $f) => $f->isAudio());

        $this->logger->info('Starting library scan', [
            'library_id' => $library->getId()->toString(),
            'library_name' => $library->getName(),
            'path' => $library->getPath()->toString(),
            'total_files' => count($audioFiles),
            'rescan' => $rescan,
        ]);

        $result = $this->fileScan->run($library, $scan, $audioFiles, $rescan, $publishDirectory, $lease);

        $this->logger->info('Library scan completed', [
            'library_id' => $library->getId()->toString(),
            'library_name' => $library->getName(),
            'total_files' => $result->filesDiscovered,
            'files_processed' => $result->filesProcessed,
            'files_skipped' => $result->filesSkipped,
        ]);

        return $result;
    }
}

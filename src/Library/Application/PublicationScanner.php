<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Service\LibraryFileScan;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Application\Service\MissingFileReconciliation;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\OpenedFile;
use Closure;
use Psr\Log\LoggerInterface;

/** Scans a library of magazines, newspapers and other PDF files. */
final class PublicationScanner
{
    /** Readers accept a PDF whose signature stands anywhere in its first 1,024 bytes. */
    private const int SIGNATURE_BYTES = 1024;

    /**
     * An import opens each file with several programs, and one folder often holds a whole
     * collection. A message for all of it could run past the queue's redelivery timeout.
     */
    private const int FILES_PER_MESSAGE = 50;

    private readonly MissingFileReconciliation $missingFiles;
    private readonly LibraryFileScan $fileScan;

    public function __construct(
        private readonly DirectoryScannerPortInterface $directoryScanner,
        private readonly LibraryFileIndexRepositoryInterface $fileIndex,
        private readonly LoggerInterface $logger,
        JobCancellationCheckpointInterface $cancellation,
        TransactionPortInterface $transaction,
    ) {
        $this->missingFiles = new MissingFileReconciliation($directoryScanner, $fileIndex, $cancellation, $transaction);
        $this->fileScan = new LibraryFileScan($fileIndex, $this->missingFiles, $logger, $cancellation, $transaction);
    }

    /**
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     *
     * @throws JobCancelledException           when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException   when another scan took the claim over
     * @throws LibraryRootUnavailableException when the library's folder is missing, empty, cannot be read or holds nothing the library knows
     */
    public function scan(Library $library, bool $rescan = false, ?Closure $publishDirectory = null, ?LibraryScanLease $lease = null): ScanResult
    {
        $scan = $this->directoryScanner->scan($library->getPath(), static function () use ($lease): void {
            $lease?->renew();
        });
        $this->missingFiles->assertRootListed(
            $library,
            $scan,
            fn (): bool => $this->fileIndex->findIndexedPathsByLibrary($library->getId()) !== [],
        );
        $publications = array_filter(
            $scan->sources,
            fn (MediaFile $file): bool => $file->isPublication() && $this->hasSignature($scan->root, $file),
        );
        $this->logger->info('Starting publication library scan', [
            'library' => $library->getSlug()->toString(),
            'discovered' => count($publications),
        ]);

        return $this->fileScan->run(
            $library,
            $scan,
            $publications,
            $rescan,
            $publishDirectory,
            $lease,
            filesPerMessage: self::FILES_PER_MESSAGE,
            indexesAllFirst: true,
        );
    }

    /** A file that cannot be opened passes, so that the scan reports it as unread instead of gone. */
    private function hasSignature(string $root, MediaFile $file): bool
    {
        $opened = OpenedFile::inside($root, $file->getAbsolutePath());
        if ($opened === null || str_contains($opened->head(self::SIGNATURE_BYTES), '%PDF-')) {
            return true;
        }
        $this->logger->warning('Skipping a file that is named like a PDF and is none: {path}', ['path' => $file->getAbsolutePath()]);

        return false;
    }
}

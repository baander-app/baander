<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Port\OutdatedBookFilesInterface;
use App\Library\Application\Service\LibraryFileScan;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Application\Service\MissingFileReconciliation;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryFileIndexRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Closure;
use Psr\Log\LoggerInterface;

/** Scans a library of EPUB books. */
final class BookScanner
{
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
        private readonly OutdatedBookFilesInterface $outdated,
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
        $books = array_filter($scan->sources, static fn (MediaFile $file): bool => $file->isBook());
        // The first of two files with one text gives the book its details, whatever order the file system lists them in.
        usort($books, static fn (MediaFile $one, MediaFile $other): int => strcmp($one->getRelativePath(), $other->getRelativePath()));
        $pdfFiles = count(array_filter($scan->sources, static fn (MediaFile $file): bool => $file->getExtension() === 'pdf'));
        $this->logger->info('Starting book library scan', [
            'library' => $library->getSlug()->toString(),
            'discovered' => count($books),
        ]);
        if ($pdfFiles > 0) {
            $this->logger->warning('A library of books takes EPUB files alone; {count} PDF files were left out', [
                'library' => $library->getSlug()->toString(),
                'count' => $pdfFiles,
            ]);
        }

        return $this->fileScan->run(
            $library,
            $scan,
            $books,
            $rescan,
            $publishDirectory,
            $lease,
            filesPerMessage: self::FILES_PER_MESSAGE,
            indexesAllFirst: true,
            outdated: $this->outdated->paths($library->getId()),
        )->withPdfFilesLeftOut($pdfFiles);
    }
}

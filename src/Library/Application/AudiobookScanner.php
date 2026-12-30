<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\DTO\MediaFile;
use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DirectoryScannerPortInterface;
use App\Library\Application\Port\SpokenAudioFoldersInterface;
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

/** Scans a library of audiobooks: the audio files, and the files beside them that describe a book. */
final class AudiobookScanner
{
    /**
     * An import reads each file and digests its audio, which takes about a second for an hour of it,
     * and the library's own folder can hold any number of books.
     */
    private const int FILES_PER_MESSAGE = 100;

    private readonly MissingFileReconciliation $missingFiles;
    private readonly LibraryFileScan $fileScan;

    public function __construct(
        private readonly DirectoryScannerPortInterface $directoryScanner,
        private readonly LibraryFileIndexRepositoryInterface $fileIndex,
        private readonly SpokenAudioFoldersInterface $folders,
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
        $files = array_filter(
            $scan->sources,
            static fn (MediaFile $file): bool => ($file->isAudio() && !self::isAttributeFile($file)) || $file->isAudiobookSidecar(),
        );
        $this->logger->info('Starting audiobook library scan', [
            'library' => $library->getSlug()->toString(),
            'discovered' => count($files),
        ]);

        return $this->fileScan->run(
            $library,
            $scan,
            $files,
            $rescan,
            $publishDirectory,
            $lease,
            filesPerMessage: self::FILES_PER_MESSAGE,
            messageFolder: $this->folders->importFolder(...),
            indexesAllFirst: true,
        );
    }

    /** macOS writes `._01.mp3` beside `01.mp3` on drives that have no room for its attributes. */
    private static function isAttributeFile(MediaFile $file): bool
    {
        return $file->getAbsolutePath() |> basename(...) |> (static fn (string $name): bool => str_starts_with($name, '._'));
    }
}

<?php

declare(strict_types=1);

namespace App\Library\Application;

use App\Library\Application\Exception\LibraryRootUnavailableException;
use App\Library\Application\Exception\LibraryScanClaimLostException;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\KeptLibraryInterface;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Domain\Event\LibraryScanCompleted;
use App\Library\Domain\Model\Library;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\JobCancelledException;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Runs one library scan under its claim: file-index maintenance through the scanners, which
 * renew the claim as they go, and the completion event. Callers decide what happens to each
 * discovered directory; the scanners commit each directory and its durable event capture before the scan
 * ends its claim as completed, so a capture failure marks the scan failed. A scan whose job
 * is cancelled stops before its next directory and is marked failed too, which ends its claim;
 * the directories it published stay published. A scan that lost its claim stops without
 * touching the claim that replaced it.
 *
 * A kept library is not walked: the server files each file when it has fetched it, and a walk would
 * file it a second time.
 */
final class LibraryDiscovery
{
    public function __construct(
        private readonly MusicScanner $musicScanner,
        private readonly MovieScanner $movieScanner,
        private readonly TvScanner $tvScanner,
        private readonly PublicationScanner $publicationScanner,
        private readonly SpokenAudioScanner $spokenAudioScanner,
        private readonly BookScanner $bookScanner,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly KeptLibraryInterface $keptLibrary,
    ) {
    }

    /**
     * @param LibraryScanLease                                    $lease            the claim the scan holds, from LibraryScanClaims::acquire()
     * @param (Closure(string, array<DiscoveredFile>): void)|null $publishDirectory
     * @param (Closure(DiscBackupObserved): void)|null            $publishDiscBackup runs for each disc backup a movie scan reconciles
     *
     * @throws JobCancelledException           when the job running the scan was cancelled
     * @throws LibraryScanClaimLostException   when another scan took the claim over
     * @throws LibraryRootUnavailableException when the library's folder is missing, empty or cannot be read
     */
    public function discover(
        Library $library,
        bool $rescan,
        LibraryScanLease $lease,
        ?Closure $publishDirectory = null,
        ?Closure $publishDiscBackup = null,
    ): ScanResult
    {
        try {
            $result = $library->isKept() ? $this->askForNewTitles($library) : match ($library->getType()) {
                LibraryType::Music => $this->musicScanner->scan($library, $rescan, $publishDirectory, $lease),
                LibraryType::Movie => $this->movieScanner->scan($library, $rescan, $publishDirectory, $lease, $publishDiscBackup),
                LibraryType::TvShow => $this->tvScanner->scan($library, $rescan, $publishDirectory, $lease),
                LibraryType::Publication => $this->publicationScanner->scan($library, $rescan, $publishDirectory, $lease),
                LibraryType::Book => $this->bookScanner->scan($library, $rescan, $publishDirectory, $lease),
                LibraryType::Audiobook, LibraryType::Podcast => $this->spokenAudioScanner->scan($library, $rescan, $publishDirectory, $lease),
            };

            $lease->complete();

            if ($result->unjudgedFolders !== []) {
                $this->logger->warning('Library scan found folders that are missing, empty or cannot be read; titles in them keep their state', [
                    'library_id' => $library->getId()->toString(),
                    'library_name' => $library->getName(),
                    'folders' => $result->unjudgedFolders,
                ]);
            }

            $this->eventDispatcher->dispatch(new LibraryScanCompleted(
                libraryId: $library->getId(),
                filesDiscovered: $result->filesDiscovered,
                filesProcessed: $result->filesProcessed,
                pdfFilesLeftOut: $result->pdfFilesLeftOut,
                kept: $library->isKept(),
            ));
        } catch (Throwable $e) {
            $this->fail($library, $lease);

            $context = [
                'library_id' => $library->getId()->toString(),
                'library_name' => $library->getName(),
            ];
            match (true) {
                $e instanceof JobCancelledException => $this->logger->info('Library scan cancelled', $context),
                $e instanceof LibraryScanClaimLostException => $this->logger->warning('Library scan stopped: it lost its claim', $context),
                default => $this->logger->error('Library scan failed', $context + ['error' => $e->getMessage()]),
            };

            throw $e;
        }

        return $result;
    }

    private function askForNewTitles(Library $library): ScanResult
    {
        $this->keptLibrary->lookForNewTitles($library->getId());

        return new ScanResult(filesDiscovered: 0, filesProcessed: 0, filesSkipped: 0);
    }

    /** Ends the claim as failed; a claim another scan holds now stays as it is. */
    private function fail(Library $library, LibraryScanLease $lease): void
    {
        try {
            $lease->fail();
        } catch (Throwable $failure) {
            $this->logger->error('The claim of a failed library scan was not ended; it lapses with its lease', [
                'library_id' => $library->getId()->toString(),
                'claim_id' => $lease->claimId()->toString(),
                'error' => $failure->getMessage(),
            ]);
        }
    }
}

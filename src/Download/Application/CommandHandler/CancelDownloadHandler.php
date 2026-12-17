<?php

declare(strict_types=1);

namespace App\Download\Application\CommandHandler;

use App\Download\Application\Command\CancelDownloadCommand;
use App\Download\Application\DTO\DownloadView;
use App\Download\Application\Service\DownloadListing;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Cancels a member's download under its row lock, so a claim cannot slip between the read and the
 * write. A work child preparing it finds its lease gone at its next write and stops; the purge
 * removes the files. The storage the download held admits the downloads waiting for it, after the
 * cancellation committed. A download that had already ended stays as it was.
 */
final readonly class CancelDownloadHandler
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private StorageAdmission $admission,
        private DownloadListing $listing,
        private TransactionPortInterface $transaction,
    ) {
    }

    /** @return ?DownloadView null when the member has no download with the public ID */
    #[AsMessageHandler]
    public function __invoke(CancelDownloadCommand $command): ?DownloadView
    {
        [$download, $cancelled] = $this->transaction->run(
            /** @return array{?OfflineDownload, bool} */
            function () use ($command): array {
                $download = $this->downloads->lockOwned($command->member, $command->download);

                return [$download, $download?->cancel() === true && $this->downloads->save($download)];
            },
        );
        if ($download === null) {
            return null;
        }
        if ($cancelled && !$download->getSelection()->original) {
            $this->admission->readmit();
        }

        return $this->listing->view($download);
    }
}

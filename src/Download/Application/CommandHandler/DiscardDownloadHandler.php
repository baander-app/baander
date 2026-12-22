<?php

declare(strict_types=1);

namespace App\Download\Application\CommandHandler;

use App\Download\Application\Command\DiscardDownloadCommand;
use App\Download\Application\DTO\AdminDownloadView;
use App\Download\Application\Service\AdminDownloadListing;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Discards a download under its row lock: one in work is cancelled as an administrator and a
 * prepared file the server holds is released. The storage it held admits the downloads waiting
 * for storage after the change committed. Files already on devices stay where they are.
 */
final readonly class DiscardDownloadHandler
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private StorageAdmission $admission,
        private AdminDownloadListing $listing,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @throws NotFoundException when no download has the public ID
     */
    #[AsMessageHandler]
    public function __invoke(DiscardDownloadCommand $command): AdminDownloadView
    {
        [$download, $changed] = $this->transaction->run(
            /** @return array{OfflineDownload, bool} */
            function () use ($command): array {
                $download = $this->downloads->lockByPublicId($command->download)
                    ?? throw new NotFoundException('No download has this public ID.');
                $changed = $download->withdraw(CancellationReason::Admin)
                    && $this->downloads->save($download);

                return [$download, $changed];
            },
        );
        if ($changed && !$download->getSelection()->original) {
            $this->admission->readmit();
        }

        return $this->listing->view($download);
    }
}

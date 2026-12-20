<?php

declare(strict_types=1);

namespace App\Download\Application\CommandHandler;

use App\Download\Application\Command\ConfirmDownloadFetchCommand;
use App\Download\Application\DTO\DownloadView;
use App\Download\Application\DTO\FetchRefusal;
use App\Download\Application\Service\DownloadListing;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\FetchConfirmation;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Confirms a fetch under the download's row lock, so a cancellation or the purge cannot slip between
 * the read and the write. The grace period is the setting's at the confirmation.
 */
final readonly class ConfirmDownloadFetchHandler
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private SystemSettingsPortInterface $settings,
        private DownloadListing $listing,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return DownloadView|FetchRefusal|null the download, fetched; why it was not confirmed; null when
     *                                       the member has no download with the public ID
     */
    #[AsMessageHandler]
    public function __invoke(ConfirmDownloadFetchCommand $command): DownloadView|FetchRefusal|null
    {
        $graceHours = (int) $this->settings->get(DownloadSettingDefinitions::GRACE_HOURS);
        $confirmed = $this->transaction->run(
            /** @return array{OfflineDownload, FetchConfirmation}|null */
            function () use ($command, $graceHours): ?array {
                $download = $this->downloads->lockOwned($command->member, $command->download);
                if ($download === null) {
                    return null;
                }
                $outcome = $download->confirmFetch($command->sha256, $graceHours);
                if ($outcome === FetchConfirmation::Confirmed) {
                    $this->downloads->save($download);
                }

                return [$download, $outcome];
            },
        );
        if ($confirmed === null) {
            return null;
        }
        [$download, $outcome] = $confirmed;

        return match ($outcome) {
            FetchConfirmation::Confirmed, FetchConfirmation::Repeated => $this->listing->view($download),
            FetchConfirmation::ChecksumMismatch => FetchRefusal::ChecksumMismatch,
            FetchConfirmation::NotReady => FetchRefusal::NotReady,
            FetchConfirmation::Gone => FetchRefusal::Gone,
        };
    }
}

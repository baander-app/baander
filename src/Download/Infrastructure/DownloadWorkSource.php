<?php

declare(strict_types=1);

namespace App\Download\Infrastructure;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadWorkItem;
use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Download\Infrastructure\Worker\DownloadEstimateExecutor;
use App\Download\Infrastructure\Worker\DownloadJobExecutor;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The estimates and the downloads waiting for a slot are the media worker's download work, each item
 * keyed by its row's ID: estimates first, since a member waits on each one in the download dialog.
 */
#[AsAlias(DownloadWorkSourceInterface::class)]
final readonly class DownloadWorkSource implements DownloadWorkSourceInterface
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private SystemSettingsPortInterface $settings,
        private DownloadJobExecutor $executor,
        private DownloadEstimateRepositoryInterface $estimates,
        private DownloadEstimateExecutor $estimator,
    ) {
    }

    public function claimable(int $limit): array
    {
        $estimates = array_map(
            static fn (Uuid $estimate): DownloadWorkItem => new DownloadWorkItem($estimate->toString(), estimate: true),
            $this->estimates->claimable($limit),
        );
        $downloads = count($estimates) >= $limit ? [] : array_map(
            static fn (Uuid $download): DownloadWorkItem => new DownloadWorkItem($download->toString()),
            $this->downloads->claimable($limit - count($estimates)),
        );

        return [...$estimates, ...$downloads];
    }

    /** The download slot limit, which a value above the video slots means all of. */
    public function slotLimit(int $videoSlots): int
    {
        return min(max(0, (int) $this->settings->get(DownloadSettingDefinitions::SLOTS)), $videoSlots);
    }

    public function run(string $key, string $holder, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        $id = Uuid::fromString($key);
        if ($this->estimates->findById($id) !== null) {
            $this->estimator->run($id, $holder, $slot, $stopRequested);

            return;
        }
        $this->executor->run($id, $holder, $slot, $stopRequested);
    }
}

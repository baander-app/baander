<?php

declare(strict_types=1);

namespace App\Download\Infrastructure;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadWorkItem;
use App\Download\Application\Port\DownloadWorkSourceInterface;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Download\Infrastructure\Worker\DownloadJobExecutor;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** The downloads waiting for a slot are the media worker's download work, each item keyed by the download's ID. */
#[AsAlias(DownloadWorkSourceInterface::class)]
final readonly class DownloadWorkSource implements DownloadWorkSourceInterface
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private SystemSettingsPortInterface $settings,
        private DownloadJobExecutor $executor,
    ) {
    }

    public function claimable(int $limit): array
    {
        return array_map(
            static fn (Uuid $download): DownloadWorkItem => new DownloadWorkItem($download->toString()),
            $this->downloads->claimable($limit),
        );
    }

    /** The download slot limit, which a value above the video slots means all of. */
    public function slotLimit(int $videoSlots): int
    {
        return min(max(0, (int) $this->settings->get(DownloadSettingDefinitions::SLOTS)), $videoSlots);
    }

    public function run(string $key, string $holder, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        $this->executor->run(Uuid::fromString($key), $holder, $slot, $stopRequested);
    }
}

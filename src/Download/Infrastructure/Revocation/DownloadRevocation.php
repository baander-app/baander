<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Revocation;

use App\Download\Application\Service\DownloadEligibility;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\Model\Uuid;

/**
 * Re-evaluates each of a member's downloads that is still in work or holds a prepared file after
 * an administrator changed what the member may download. The member's download rows are locked in
 * ID order; a download the member can no longer have is cancelled as it stands, and a file the
 * server holds for them is released. Files already on the member's devices are not touched.
 */
final readonly class DownloadRevocation
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DownloadEligibility $eligibility,
    ) {
    }

    /** Requires the transaction that wrote the permission or library access change. */
    public function withdrawIneligible(Uuid $userId): int
    {
        $withdrawn = 0;
        foreach ($this->downloads->lockOwnedBy($userId) as $download) {
            $state = $download->getDownloadState();
            if (!$state->isActive() && !$state->holdsFile()) {
                continue;
            }
            $refusal = $this->eligibility->refusalForDownload($download);
            if ($refusal !== null && $download->withdraw($refusal->cancellation())) {
                $this->downloads->save($download);
                ++$withdrawn;
            }
        }

        return $withdrawn;
    }
}

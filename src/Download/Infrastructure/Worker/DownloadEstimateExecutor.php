<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Measures one estimate in a media child: it claims the row under a new lease generation, checks the
 * member's eligibility, encodes and scores the samples and makes the row ready. A run whose slot is
 * taken back or whose worker stops keeps its finished samples and gives the estimate back to the
 * queue. The samples live under the estimate's directory in the convert storage, which goes once the
 * estimate ends.
 */
final readonly class DownloadEstimateExecutor
{
    public function __construct(
        private DownloadEstimateRepositoryInterface $estimates,
        private DownloadEligibility $eligibility,
        private DownloadSampling $sampling,
        private DownloadEncodeThreads $threads,
        private LoggerInterface $logger,
        #[Autowire(env: 'CONVERT_STORAGE_PATH')]
        private string $storagePath,
    ) {
    }

    /** @param Closure(): bool $stopRequested */
    public function run(Uuid $estimateId, string $holder, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        $lease = $this->estimates->claim($estimateId, $holder, DownloadRun::LEASE_SECONDS);
        $estimate = $lease === null ? null : $this->estimates->findById($estimateId);
        if ($lease === null || $estimate === null) {
            return;
        }
        $directory = $this->directory($estimate);
        $refusal = $this->eligibility->refusalForVideoId($estimate->getUserId(), $estimate->getVideoId());
        if ($refusal !== null) {
            $this->estimates->release($lease, $refusal->cancellation());
            new Filesystem()->remove($directory);

            return;
        }
        $run = new EstimateRun($this->estimates, $lease, $slot, $stopRequested);
        try {
            $result = $this->sampling->measure($estimate->getVideoId(), $estimate->getRequest(), $directory, $run, $this->threads->perCommand());
        } catch (OfflineEncodeFailedException $failure) {
            $this->logger->warning('A download estimate failed to measure.', ['estimate' => $estimate->getPublicId()->toString(), 'reason' => $failure->error->value, 'exception' => $failure]);
            $this->estimates->release($lease, FailureReason::from($failure->error->value));
            new Filesystem()->remove($directory);

            return;
        }
        if ($result === null) {
            if ($run->deferred()) {
                $this->estimates->release($lease, null);
            }

            return;
        }
        if ($this->estimates->complete($lease, $result)) {
            new Filesystem()->remove($directory);
        }
    }

    public function directory(DownloadEstimate $estimate): string
    {
        return $this->storagePath . '/downloads/estimates/' . $estimate->getPublicId()->toString();
    }
}

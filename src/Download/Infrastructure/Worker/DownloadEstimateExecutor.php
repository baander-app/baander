<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\EstimateLease;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Measures one estimate in a media child: it claims the row under a new lease generation, checks the
 * member's eligibility, encodes and scores the samples and makes the row ready. A run whose slot is
 * taken back or whose worker stops keeps its finished samples and gives the estimate back to the
 * queue. The samples live under the estimate's directory in the convert storage, which goes once the
 * estimate ends. Whatever goes wrong after the claim ends the estimate, as DownloadJobExecutor ends
 * a download.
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

    /**
     * @param Closure(): bool $stopRequested
     *
     * @throws NativeExecutionException when a command of the ended estimate may still run on the slot
     */
    public function run(Uuid $estimateId, string $holder, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        if ($this->estimates->failAbandoned($estimateId, DownloadRun::LAPSED_LEASES)) {
            $this->logger->error('A download estimate failed because its media child died in several runs in a row.', ['estimate' => $this->estimates->findById($estimateId)?->getPublicId()->toString()]);

            return;
        }
        $lease = $this->estimates->claim($estimateId, $holder, DownloadRun::LEASE_SECONDS);
        $estimate = $lease === null ? null : $this->estimates->findById($estimateId);
        if ($lease === null || $estimate === null) {
            return;
        }
        $directory = $this->directory($estimate);
        try {
            $this->measure($estimate, $lease, $directory, $slot, $stopRequested);
        } catch (OfflineEncodeFailedException $failure) {
            $this->logger->warning('A download estimate failed to measure.', ['estimate' => $estimate->getPublicId()->toString(), 'reason' => $failure->error->value, 'exception' => $failure]);
            $this->estimates->release($lease, FailureReason::from($failure->error->value));
            new Filesystem()->remove($directory);
        } catch (Throwable $failure) {
            $this->logger->error('A download estimate ended on an unexpected error.', ['estimate' => $estimate->getPublicId()->toString(), 'exception' => $failure]);
            $this->estimates->release($lease, FailureReason::EncodeFailed);
            if ($failure instanceof NativeExecutionException && $failure->uncertain) {
                throw $failure;
            }
            new Filesystem()->remove($directory);
        }
    }

    /** @param Closure(): bool $stopRequested */
    private function measure(DownloadEstimate $estimate, EstimateLease $lease, string $directory, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        $refusal = $this->eligibility->refusalForVideoId($estimate->getUserId(), $estimate->getVideoId());
        if ($refusal !== null) {
            $this->estimates->release($lease, $refusal->cancellation());
            new Filesystem()->remove($directory);

            return;
        }
        $run = new EstimateRun($this->estimates, $lease, $slot, $stopRequested);
        $result = $this->sampling->measure($estimate->getVideoId(), $estimate->getRequest(), $directory, $run, $this->threads->perCommand());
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

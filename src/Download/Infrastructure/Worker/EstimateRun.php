<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Domain\Model\EstimateLease;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * One claim of an estimate in its media child, asked as DownloadRun is: the slot channel on every
 * question, the worker's stop each second and the lease's renewal every ten. A run whose slot is
 * taken back or whose worker stops gives the estimate back to the queue; a lost lease writes nothing.
 */
#[Exclude]
final class EstimateRun implements OfflineEncodeMonitorInterface
{
    private bool $deferred = false;
    private bool $lost = false;
    private float $nextRenewal;
    private float $nextStopCheck = 0.0;
    private ?int $recorded = null;

    /** @param Closure(): bool $stopRequested */
    public function __construct(
        private readonly DownloadEstimateRepositoryInterface $estimates,
        public readonly EstimateLease $lease,
        private readonly DownloadSlotInterface $slot,
        private readonly Closure $stopRequested,
    ) {
        $this->nextRenewal = self::now() + DownloadRun::RENEW_SECONDS;
    }

    public function proceed(): bool
    {
        if ($this->lost || $this->deferred) {
            return false;
        }
        $now = self::now();
        $this->deferred = $this->slot->yieldReason() !== null;
        if (!$this->deferred && $now >= $this->nextStopCheck) {
            $this->nextStopCheck = $now + DownloadRun::STOP_CHECK_SECONDS;
            $this->deferred = ($this->stopRequested)();
        }
        if ($this->deferred) {
            return false;
        }
        if ($now >= $this->nextRenewal) {
            $this->nextRenewal = $now + DownloadRun::RENEW_SECONDS;
            $this->lost = !$this->estimates->renew($this->lease, DownloadRun::LEASE_SECONDS);
        }

        return !$this->lost;
    }

    /** An estimate pins no encoder: its samples are measured again under another. */
    public function encoderChosen(string $encoder, string $ffmpegBuild): void
    {
    }

    public function progress(OfflineEncodeStage $stage, int $percent): void
    {
        if ($this->lost || $this->recorded === $percent) {
            return;
        }
        $this->lost = !$this->estimates->recordProgress($this->lease, $percent);
        $this->recorded = $percent;
    }

    /** Whether the run stopped for its slot or its worker, which gives the estimate back to the queue. */
    public function deferred(): bool
    {
        return $this->deferred && !$this->lost;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}

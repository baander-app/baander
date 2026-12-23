<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Port\DownloadYieldReason;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\EncoderPin;
use App\Download\Domain\Model\PauseReason;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\QueueReason;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Transcode\Application\DTO\OfflineEncodeStage;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Filesystem\Filesystem;

/**
 * One claim of a download in its media child, as the encode asks about it: the slot channel on every
 * question, the worker's stop each second and the lease's renewal every ten. Once a question is
 * answered no, every later one is too, and the run says what the download becomes: paused for the
 * reason its slot was taken back, queued when the worker stops, or nothing when the lease is gone,
 * because a cancellation or a newer claim owns the row.
 */
#[Exclude]
final class DownloadRun implements OfflineEncodeMonitorInterface
{
    public const int LEASE_SECONDS = 30;
    public const float RENEW_SECONDS = 10.0;
    public const float STOP_CHECK_SECONDS = 1.0;

    /** How many leases in a row may lapse, each with a dead child behind it, before the work is given up. */
    public const int LAPSED_LEASES = 3;

    private PauseReason|QueueReason|null $deferral = null;
    private bool $lost = false;
    private float $nextRenewal;
    private float $nextStopCheck = 0.0;
    /** @var array{PreparationStage, int}|null */
    private ?array $recorded = null;

    /**
     * @param ?PreparationStage $claimedStage the stage the claim found; a resumed run records earlier ones again
     * @param Closure(): bool $stopRequested
     */
    public function __construct(
        private readonly OfflineDownloadRepositoryInterface $downloads,
        public readonly DownloadLease $lease,
        private readonly ?PreparationStage $claimedStage,
        private readonly ?EncoderPin $pin,
        private readonly string $workDirectory,
        private readonly DownloadSlotInterface $slot,
        private readonly Closure $stopRequested,
    ) {
        $this->nextRenewal = self::now() + self::RENEW_SECONDS;
    }

    public function proceed(): bool
    {
        if ($this->lost || $this->deferral !== null) {
            return false;
        }
        $taken = $this->slot->yieldReason();
        if ($taken !== null) {
            $this->deferral = match ($taken) {
                DownloadYieldReason::LivePlayback => PauseReason::LivePlayback,
                DownloadYieldReason::Estimate => PauseReason::Estimate,
            };

            return false;
        }
        $now = self::now();
        if ($now >= $this->nextStopCheck) {
            $this->nextStopCheck = $now + self::STOP_CHECK_SECONDS;
            if (($this->stopRequested)()) {
                $this->deferral = QueueReason::Slot;

                return false;
            }
        }
        if ($now >= $this->nextRenewal) {
            $this->nextRenewal = $now + self::RENEW_SECONDS;
            $this->lost = !$this->downloads->renew($this->lease, self::LEASE_SECONDS);
        }

        return !$this->lost;
    }

    public function held(): bool
    {
        return $this->slot->held();
    }

    /** A pin that names another encoder or build discards the work, whose chunks would not join with new ones. */
    public function encoderChosen(string $encoder, string $ffmpegBuild): void
    {
        $chosen = new EncoderPin($encoder, $ffmpegBuild);
        if ($this->pin?->toArray() === $chosen->toArray()) {
            return;
        }
        if ($this->pin !== null) {
            new Filesystem()->remove($this->workDirectory);
        }
        $this->lost = $this->lost || !$this->downloads->pinEncoder($this->lease, $chosen);
    }

    public function progress(OfflineEncodeStage $stage, int $percent): void
    {
        $preparation = match ($stage) {
            OfflineEncodeStage::Sampling => PreparationStage::Sampling,
            OfflineEncodeStage::Audio => PreparationStage::Audio,
            OfflineEncodeStage::Video => PreparationStage::Video,
            OfflineEncodeStage::Finishing => PreparationStage::Finishing,
        };
        $this->record($preparation, $percent);
    }

    /** Skips a write that repeats the last stage and percent. */
    public function record(PreparationStage $stage, int $percent): void
    {
        if ($this->lost || $this->recorded === [$stage, $percent]) {
            return;
        }
        $this->lost = !$this->downloads->recordProgress($this->lease, $stage, $percent, $stage->comesAfter($this->claimedStage));
        $this->recorded = [$stage, $percent];
    }

    /** What the download becomes when the run stopped: paused, queued, or nothing for a lost lease. */
    public function deferral(): PauseReason|QueueReason|null
    {
        return $this->lost ? null : $this->deferral;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}

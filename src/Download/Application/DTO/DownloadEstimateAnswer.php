<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\EstimateState;
use App\Download\Domain\Model\FailureReason;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A download's estimated size: computed at once for the Original and the bitrate and size modes, or a
 * member's measured estimate of a quality level, with the quality its samples scored once measured.
 */
#[Exclude]
final readonly class DownloadEstimateAnswer
{
    /**
     * @param ?PublicId $estimate the measured estimate, null for a computed size
     * @param ?int $queuePosition how many estimates a media worker takes before this queued one, itself included
     */
    private function __construct(
        public ?PublicId $estimate,
        public EstimateState $state,
        public ?int $estimatedBytes,
        public ?EstimateResult $quality,
        public ?int $queuePosition,
        public int $progressPercent,
        public FailureReason|CancellationReason|null $reason,
    ) {
    }

    public static function computed(int $estimatedBytes): self
    {
        return new self(null, EstimateState::Ready, $estimatedBytes, null, null, 100, null);
    }

    public static function measured(DownloadEstimate $estimate, ?int $queuePosition): self
    {
        $result = $estimate->getResult();

        return new self(
            $estimate->getPublicId(),
            $estimate->getEstimateState(),
            $result?->estimatedBytes,
            $result,
            $queuePosition,
            $estimate->getProgressPercent(),
            $estimate->getReason(),
        );
    }

    public function pending(): bool
    {
        return $this->state === EstimateState::Queued || $this->state === EstimateState::Running;
    }
}

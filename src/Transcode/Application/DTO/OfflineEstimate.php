<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/**
 * A quality-level download's measured estimate: the file's predicted size from the sample encodes'
 * ratio to the source, and the perceptual quality of the samples' frames.
 */
final readonly class OfflineEstimate
{
    /**
     * @param int $estimatedBytes the predicted file: video, audio and the index the join adds
     * @param int $samples how many samples were encoded and scored
     * @param float $meanScore the mean VMAF score of the scored frames
     * @param float $lowScore the 5th percentile of the scored frames' VMAF scores
     */
    public function __construct(
        public int $estimatedBytes,
        public int $samples,
        public VmafModel $model,
        public float $meanScore,
        public float $lowScore,
        public ScoreBasis $basis,
    ) {
    }
}

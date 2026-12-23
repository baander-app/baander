<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/** What a download's sample encodes measured: the video's predicted bytes and the samples' frame scores. */
final readonly class SampleMeasurement
{
    /**
     * @param int $videoBytes the source's video bytes times the encoded samples' bytes over the source samples'
     * @param int $frames the frames of the video from its first keyframe
     * @param float $seconds the video's length from its first keyframe
     * @param list<float> $scores the scored frames of every sample; at least one
     */
    public function __construct(
        public int $videoBytes,
        public int $samples,
        public int $frames,
        public float $seconds,
        public array $scores,
    ) {
        if ($videoBytes < 1 || $samples < 1 || $frames < 1 || $scores === []) {
            throw new InvalidArgumentException('A measurement predicts video bytes from scored samples.');
        }
    }

    public function meanScore(): float
    {
        return array_sum($this->scores) / count($this->scores);
    }

    /** The 5th percentile of the frame scores, by nearest rank. */
    public function lowScore(): float
    {
        $scores = $this->scores;
        sort($scores);

        return $scores[max(0, (int) ceil(0.05 * count($scores)) - 1)];
    }
}

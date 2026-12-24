<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

use InvalidArgumentException;

/** The frame FFmpeg decodes a source's video to in memory, after any turn by the stream's display matrix. */
final readonly class SourceFrame
{
    /** @param float $sampleAspectRatio the width of a pixel as it shows, in units of its height */
    public function __construct(
        public int $width,
        public int $height,
        public float $sampleAspectRatio = 1.0,
        public bool $turned = false,
    ) {
        if (!is_finite($sampleAspectRatio) || $sampleAspectRatio <= 0.0) {
            throw new InvalidArgumentException('A sample aspect ratio is positive.');
        }
    }

    /** The width the frame shows at with square pixels, its height kept. */
    public function displayWidth(): float
    {
        return $this->width * $this->sampleAspectRatio;
    }
}

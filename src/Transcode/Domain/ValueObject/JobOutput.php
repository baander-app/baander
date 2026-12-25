<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

/**
 * The streams a job writes, as its worker orders them from FFmpeg. A copied stream has the source's
 * values; a bitrate or frame rate the source does not state is 0. Bitrates are in bits per second.
 */
final readonly class JobOutput
{
    public function __construct(
        public string $videoCodec,
        public int $videoBitrate,
        public float $framerate,
        public ?string $audioCodec,
        public int $audioBitrate,
    ) {}
}

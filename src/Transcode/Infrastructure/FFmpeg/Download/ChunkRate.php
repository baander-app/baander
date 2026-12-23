<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadRateMode;
use InvalidArgumentException;

/**
 * The rate one chunk encodes at: a constant-quality value in the quality mode, or an average rate
 * in the bitrate and size modes. An average rate peaks at one and a half times itself over a buffer
 * of two seconds of it.
 */
final readonly class ChunkRate
{
    /**
     * @param ?int $bitrate the average rate in bits per second; the quality mode names one only for a capped
     *                      constant-quality control, VAAPI's QVBR
     */
    private function __construct(
        public DownloadRateMode $mode,
        public float $quality,
        public ?int $bitrate,
    ) {
    }

    public static function quality(float $value, ?int $bitrate = null): self
    {
        if (!is_finite($value) || $value < 0.0 || ($bitrate !== null && $bitrate < 1)) {
            throw new InvalidArgumentException('Invalid constant-quality value.');
        }

        return new self(DownloadRateMode::Quality, $value, $bitrate);
    }

    public static function average(DownloadRateMode $mode, int $bitsPerSecond): self
    {
        if ($mode === DownloadRateMode::Quality || $bitsPerSecond < 1) {
            throw new InvalidArgumentException('An average rate belongs to the bitrate or size mode and is positive.');
        }

        return new self($mode, 0.0, $bitsPerSecond);
    }

    /** @return list<string> the average rate, its peak and its buffer */
    public function averageOptions(): array
    {
        $bitrate = $this->bitrate ?? throw new InvalidArgumentException('This rate names no average rate.');

        return ['-b:v', (string) $bitrate, '-maxrate', (string) $this->peak(), '-bufsize', (string) (2 * $bitrate)];
    }

    /**
     * The peak rate in bits per second, rounded up because libvvenc refuses one below 1.5 times the
     * average; null when this rate names no average rate.
     */
    public function peak(): ?int
    {
        return $this->bitrate === null ? null : intdiv($this->bitrate * 3 + 1, 2);
    }

    /** The highest average rate whose peak stays within $peak bits per second. */
    public static function averageWithin(int $peak): int
    {
        return intdiv($peak * 2, 3);
    }
}

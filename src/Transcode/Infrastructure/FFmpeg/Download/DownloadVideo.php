<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;

/**
 * The picture a download encodes and the encoder that encodes it, the same for every chunk.
 *
 * HDR is kept only in 10-bit HEVC or AV1 from an HDR source; otherwise an HDR source is tone-mapped
 * to BT.709. The tier's frame bounds the picture, and no tier keeps the source's frame.
 */
final readonly class DownloadVideo
{
    /**
     * @param ?QualityTier $tier the ladder tier whose frame bounds the picture, or null to keep the source's frame
     * @param ?int $peakBitrate the highest peak rate any chunk takes, in bits per second, which the pinned level
     *                          holds: the budget loop's in the bitrate and size modes, null in the quality mode
     * @param ?float $sourceStartTime the start time FFmpeg reads from the source opened at its head; a Blu-ray
     *                                title with entry points is entered on that clock
     */
    public function __construct(
        public VideoSourceInput $source,
        public VideoProbeResult $probe,
        public SourcePicture $picture,
        public DownloadEncoder $encoder,
        public int $bitDepth,
        public bool $hdr,
        public ?QualityTier $tier = null,
        public ?int $peakBitrate = null,
        public ?float $sourceStartTime = null,
    ) {
        if (!isset($encoder->controls[$bitDepth])) {
            throw new InvalidArgumentException(sprintf('%s is not qualified for %d-bit downloads.', $encoder->encoder, $bitDepth));
        }
        if (!in_array($encoder->accelerator, [HardwareAccelerator::None, HardwareAccelerator::Vaapi], true)) {
            throw new InvalidArgumentException(sprintf('%s makes no downloads: only software and VAAPI encoders are measured.', $encoder->encoder));
        }
        if ($hdr && ($encoder->codec === 'h264' || $bitDepth !== 10 || $probe->colorSpace?->isHdr() !== true)) {
            throw new InvalidArgumentException('HDR is kept only from an HDR source in 10-bit HEVC or AV1.');
        }
        if ($picture->doviProfile === 5) {
            throw new InvalidArgumentException('A Dolby Vision profile 5 source has no base layer to encode.');
        }
        if ($probe->width < 2 || $probe->height < 2 || !is_finite($probe->framerate) || $probe->framerate <= 0.0) {
            throw new InvalidArgumentException('A download needs the source\'s frame and frame rate.');
        }
    }

    /**
     * The encoded frame: the source's display shape fitted inside the tier's frame, with square pixels
     * and even sides, never larger than the source shows; or the source's own frame, its sides
     * rounded down to even.
     *
     * @return array{int, int}
     */
    public function frame(): array
    {
        $width = $this->probe->width;
        $height = $this->probe->height;
        if ($this->tier === null) {
            return [$width - $width % 2, $height - $height % 2];
        }
        $displayWidth = $this->picture->displayWidth($width);
        $scale = min(1.0, $this->tier->width / $displayWidth, $this->tier->height / $height);
        $even = static fn (float $side): int => max(2, 2 * (int) round($side / 2));

        return [$even($displayWidth * $scale), $even($height * $scale)];
    }

    public function withPeakBitrate(int $peakBitrate): self
    {
        return clone($this, ['peakBitrate' => $peakBitrate]);
    }

    /** The codec level every chunk's encoder pins: the lowest that holds the frame, the frame rate and the peak rate. */
    public function level(): int
    {
        [$width, $height] = $this->frame();

        return CodecLevel::of($this->encoder->codec, $width, $height, $this->probe->framerate, $this->peakBitrate);
    }

    public function scales(): bool
    {
        return [$this->probe->width, $this->probe->height] !== $this->frame()
            || ($this->tier !== null && !$this->picture->squarePixels());
    }
}

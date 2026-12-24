<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\SourceInputClauses;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use RuntimeException;

/**
 * The picture a download encodes and the encoder that encodes it, the same for every chunk.
 *
 * HDR is kept only in 10-bit HEVC, AV1 or VVC from an HDR source; otherwise an HDR source is
 * tone-mapped to BT.709. VVC is Main 10 even when its source is SDR. The tier's frame bounds the
 * picture, and no tier keeps the source's frame.
 *
 * A Dolby Vision profile 5 source has no base layer: libplacebo reshapes it into BT.2020 PQ, so it
 * counts as an HDR source, and on lavapipe only up to the 1080p tier's frame. libplacebo also
 * tone-maps another HDR source to SDR when the download runs it on a GPU.
 */
final readonly class DownloadVideo
{
    /** SVT-AV1 refuses a target rate above it. */
    private const int SVT_AV1_HIGHEST_BITRATE = 100_000_000;

    /** The least share of a disc title's stated length that FFmpeg has to read. */
    private const float DISC_TITLE_SHARE = 0.9;

    /**
     * @param ?QualityTier $tier the ladder tier whose frame bounds the picture, or null to keep the source's frame
     * @param ?int $peakBitrate the highest peak rate any chunk takes, in bits per second, which the pinned level
     *                          holds: the budget loop's in the bitrate and size modes, null in the quality mode
     * @param ?float $sourceStartTime the start time FFmpeg reads from the source opened at its head; a Blu-ray
     *                                title with entry points is entered on that clock
     * @param ?LibplaceboDevice $libplacebo the Vulkan device libplacebo filters the picture on; null for
     *                                      the software tone map or a picture that needs none
     * @param bool $variableRate whether frames present off the beat of the source's stated frame rate
     * @param ?DownloadBurnIn $burnIn the subtitle drawn into the picture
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
        public ?LibplaceboDevice $libplacebo = null,
        public bool $variableRate = false,
        public ?DownloadBurnIn $burnIn = null,
    ) {
        if (!isset($encoder->controls[$bitDepth])) {
            throw new InvalidArgumentException(sprintf('%s is not qualified for %d-bit downloads.', $encoder->encoder, $bitDepth));
        }
        if (!in_array($encoder->accelerator, [HardwareAccelerator::None, HardwareAccelerator::Vaapi], true)) {
            throw new InvalidArgumentException(sprintf('%s makes no downloads: only software and VAAPI encoders are measured.', $encoder->encoder));
        }
        if ($hdr && ($encoder->codec === 'h264' || $bitDepth !== 10 || !$this->hdrSource())) {
            throw new InvalidArgumentException('HDR is kept only from an HDR source in 10-bit HEVC, AV1 or VVC.');
        }
        if ($probe->width < 2 || $probe->height < 2 || !is_finite($probe->framerate) || $probe->framerate <= 0.0) {
            throw new InvalidArgumentException('A download needs the source\'s frame and frame rate.');
        }
        $this->checkLibplacebo();
    }

    /** Whether the source's picture is HDR: tagged PQ or HLG, or a Dolby Vision profile 5 picture reshaped to PQ. */
    public function hdrSource(): bool
    {
        return $this->picture->profile5() || $this->probe->isHdr();
    }

    /** Whether the picture that keeps its HDR is HLG; otherwise it is PQ, as libplacebo reshapes a profile 5 picture to. */
    public function hlg(): bool
    {
        return !$this->picture->profile5() && in_array($this->probe->colorSpace?->transfer, ['arib-std-b67', 'hlg'], true);
    }

    /** The options that open the source at a position, in seconds, for its video alone. */
    public function openAt(float $position): SourceInputClauses
    {
        return SourceInputClauses::open(
            $this->source,
            $position,
            hasAudio: false,
            sourceTimestampOrigin: $this->probe->sourceTimestampOrigin,
            sourceStartTime: $this->sourceStartTime,
            trimsLead: true,
        );
    }

    /**
     * Refuses a disc title of which FFmpeg reads less than nine tenths. FFmpeg's DVD demuxer ends at a
     * title's first jump back, as a quiz or a picture gallery makes, and reports no error.
     *
     * @param float $seconds how much of the source FFmpeg reads
     *
     * @throws RuntimeException when the disc title ends early
     */
    public function assertReadWhole(float $seconds): void
    {
        if ($this->source->isDisc() && $seconds < self::DISC_TITLE_SHARE * $this->probe->duration) {
            throw new RuntimeException(sprintf('FFmpeg reads only %.1f of the disc title\'s %.1f seconds, as of a title that jumps between its parts.', $seconds, $this->probe->duration));
        }
    }

    /**
     * The encoded frame: the source's display shape fitted inside the tier's frame, which stands upright
     * for a source that shows taller than wide, with square pixels and even sides, never larger than the
     * source shows; or the source's own frame, its sides rounded down to even.
     *
     * @return array{int, int}
     */
    public function frame(): array
    {
        return self::frameOf($this->probe, $this->picture, $this->tier);
    }

    /**
     * frame() of a download of the source at the tier, before the encoder is chosen.
     *
     * @return array{int, int}
     */
    public static function frameOf(VideoProbeResult $probe, SourcePicture $picture, ?QualityTier $tier): array
    {
        [$width, $height] = $picture->turned($probe->width, $probe->height);
        if ($tier === null) {
            return [$width - $width % 2, $height - $height % 2];
        }
        $displayWidth = $picture->displayWidth($width);
        $tier = $tier->framing($width, $height, $displayWidth / $width);
        $scale = min(1.0, $tier->width / $displayWidth, $tier->height / $height);
        $even = static fn (float $side): int => max(2, 2 * (int) round($side / 2));

        return [$even($displayWidth * $scale), $even($height * $scale)];
    }

    public function withPeakBitrate(int $peakBitrate): self
    {
        return clone($this, ['peakBitrate' => $peakBitrate]);
    }

    public function withVariableRate(): self
    {
        return clone($this, ['variableRate' => true]);
    }

    public function withBurnIn(?DownloadBurnIn $burnIn): self
    {
        return clone($this, ['burnIn' => $burnIn]);
    }

    /** The codec level every chunk's encoder pins: the lowest that holds the frame, the frame rate and the peak rate. */
    public function level(): int
    {
        [$width, $height] = $this->frame();

        return CodecLevel::of($this->encoder->codec, $width, $height, $this->probe->framerate, $this->peakBitrate);
    }

    /** The highest average rate a chunk may take, in bits per second: its peak stays within the highest level that holds the picture. */
    public function highestBitrate(): int
    {
        [$width, $height] = $this->frame();
        $bitrate = ChunkRate::averageWithin(CodecLevel::highestPeakBitrate($this->encoder->codec, $width, $height, $this->probe->framerate));

        return $this->encoder->encoder === 'libsvtav1' ? min($bitrate, self::SVT_AV1_HIGHEST_BITRATE) : $bitrate;
    }

    /**
     * libplacebo reshapes a profile 5 picture and nothing else does; it otherwise only tone-maps an HDR
     * source to SDR. lavapipe feeds no VAAPI encoder, and a GPU feeds only the VAAPI device it is
     * derived from.
     */
    private function checkLibplacebo(): void
    {
        $device = $this->libplacebo;
        $profile5 = $this->picture->profile5();
        if ($device === null) {
            if ($profile5) {
                throw new InvalidArgumentException('A Dolby Vision profile 5 source has no base layer: libplacebo must reshape it.');
            }

            return;
        }
        if (!$profile5 && (!$this->hdrSource() || $this->hdr)) {
            throw new InvalidArgumentException('libplacebo filters only a profile 5 picture or an HDR picture tone-mapped to SDR.');
        }
        if ($profile5 && !$device->convertsFrame(...$this->frame())) {
            throw new InvalidArgumentException(sprintf('%s converts a profile 5 picture only up to %dx%d.', $device->driver, ...LibplaceboDevice::LAVAPIPE_FRAME));
        }
        if ($this->encoder->accelerator === HardwareAccelerator::Vaapi && $this->encoder->device !== $device->vaapiDevice) {
            throw new InvalidArgumentException('A VAAPI encoder takes libplacebo\'s output only from the Vulkan device derived from its own VAAPI device.');
        }
    }

    public function scales(): bool
    {
        return $this->picture->turned($this->probe->width, $this->probe->height) !== $this->frame()
            || ($this->tier !== null && !$this->picture->squarePixels());
    }
}

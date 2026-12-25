<?php

declare(strict_types=1);

namespace App\Transcode\Domain\ValueObject;

use JsonSerializable;

/**
 * Resolved hardware encoder configuration.
 *
 * Produced by HardwareCapabilitiesProber at boot. Carries all information
 * needed to build a complete hardware-aware FFmpeg command: hwaccel init
 * flags, decoder selection, output encoder, device path, and filter strategy.
 */
final readonly class EncoderProfile implements JsonSerializable
{
    /** The frame assumed of every encoder, 4096x2304: it holds the 4K tier and DCI 4K. */
    public const array COMMON_FRAME = [4096, 2304];

    /**
     * An encoder's bitrate over libx265's at the same picture: the median that scripts/stream-calibration
     * measured with VMAF on five films. An encoder this table lacks has the factor 1: libx265 itself
     * and the HEVC encoders of NVENC, Quick Sync, AMF and VideoToolbox. Those four and their H.264
     * encoders were not measured; they take the lowest factor of their codec.
     */
    private const array STREAM_RATE_FACTORS = [
        'libx264' => 1.15,
        'h264_vaapi' => 1.55,
        'h264_nvenc' => 1.15,
        'h264_qsv' => 1.15,
        'h264_amf' => 1.15,
        'h264_videotoolbox' => 1.15,
        'hevc_vaapi' => 1.55,
        'libsvtav1' => 1.05,
        'libvvenc' => 0.7,
    ];

    /**
     * @param array{int, int}|null $maxFrame the largest frame, as width and height, a hardware encoder
     *        encoded at worker start; null where it was not measured
     * @param array{int, int}|null $maxUprightFrame the largest frame taller than wide it encoded then
     *        beyond that one; null where there was none
     */
    public function __construct(
        public HardwareAccelerator $accelerator,
        public string $encoder,
        public string $decoder,
        public string $hwaccelMethod,
        public string $hwaccelDevice,
        public string $hwaccelOutputFormat,
        public ?array $maxFrame = null,
        public ?array $maxUprightFrame = null,
    ) {
    }

    /**
     * Software-only profile (fallback / default).
     */
    public static function software(string $encoder = 'libx265'): self
    {
        return new self(
            accelerator: HardwareAccelerator::None,
            encoder: $encoder,
            decoder: '',
            hwaccelMethod: '',
            hwaccelDevice: '',
            hwaccelOutputFormat: '',
        );
    }

    /**
     * Create from an encoder name with auto-detected accelerator.
     */
    public static function fromEncoderName(string $encoder, string $devicePath = ''): self
    {
        $accel = HardwareAccelerator::fromEncoderName($encoder);

        if ($accel === HardwareAccelerator::None) {
            return self::software($encoder);
        }

        return new self(
            accelerator: $accel,
            encoder: $encoder,
            decoder: '', // Resolved per-source at encode time
            hwaccelMethod: $accel->ffmpegHwaccelMethod(),
            hwaccelDevice: $devicePath ?: $accel->defaultDevicePath(),
            hwaccelOutputFormat: $accel->hwaccelOutputFormat(),
        );
    }

    /**
     * Whether the encoder takes a frame this large. libx265 takes every frame of the ladder: x265 4.0
     * encodes 12288x6912 at HEVC level 7. libx264 stops at 8192x4352, the frame of H.264's top level
     * 6.2. libvvenc stops at VVC level 6.3's 80,216,064 luma samples and max-side squared limit. A
     * hardware encoder takes the largest frame it encoded at worker start, whose limit varies with
     * the device generation. SVT-AV1 marks frames of 8K and more experimental and needs over 4 GB for
     * one 6K frame, so it keeps the common frame, as does a hardware encoder never measured. A software
     * encoder's limit is one of pixels and of the longer side, so it holds for an upright frame too; a
     * device limits the width and the height separately, so its upright frame is measured by itself.
     */
    public function encodesFrame(int $width, int $height): bool
    {
        if ($this->encoder === 'libvvenc') {
            return $width > 0 && $height > 0
                && $width * $height <= 80_216_064
                && max($width, $height) ** 2 <= 80_216_064 * 8;
        }
        $largest = match (true) {
            $this->encoder === 'libx265' => [PHP_INT_MAX, PHP_INT_MAX],
            $this->encoder === 'libx264' => [8192, 4352],
            $this->isHardware() => $this->maxFrame ?? self::COMMON_FRAME,
            default => self::COMMON_FRAME,
        };
        $upright = $this->isHardware() ? $this->maxUprightFrame ?? $largest : array_reverse($largest);

        return $width <= $largest[0] && $height <= $largest[1]
            || $width <= $upright[0] && $height <= $upright[1];
    }

    /** The profile with the largest frame its encoder encoded. */
    public function withMaxFrame(int $width, int $height): self
    {
        return clone($this, ['maxFrame' => [$width, $height]]);
    }

    /** The profile with the largest frame taller than wide its encoder encoded. */
    public function withMaxUprightFrame(int $width, int $height): self
    {
        return clone($this, ['maxUprightFrame' => [$width, $height]]);
    }

    /** The profile whose decoder hands over frames in memory, while its device still filters and encodes. */
    public function decodingInMemory(): self
    {
        return $this->hwaccelMethod === '' ? $this : clone($this, ['decoder' => '', 'hwaccelMethod' => '', 'hwaccelOutputFormat' => '']);
    }

    /** Whether a worker takes the frame: within its last observed encoder's limit, or the common frame before it has reported one. */
    public static function workerEncodes(?self $profile, int $width, int $height): bool
    {
        return $profile?->encodesFrame($width, $height) ?? ($width <= self::COMMON_FRAME[0] && $height <= self::COMMON_FRAME[1]);
    }

    /** What a quality tier's rates, which are libx265's, are multiplied by for a stream of this encoder. */
    public function streamRateFactor(): float
    {
        return self::STREAM_RATE_FACTORS[$this->encoder] ?? 1.0;
    }

    /**
     * Whether hardware acceleration is active.
     */
    public function isHardware(): bool
    {
        return $this->accelerator !== HardwareAccelerator::None;
    }

    /**
     * Build FFmpeg hwaccel input flags (placed before -i).
     */
    public function hwaccelInputFlags(): string
    {
        if (!$this->isHardware()) {
            return '';
        }

        $flags = sprintf('-hwaccel %s', $this->hwaccelMethod);

        if ($this->hwaccelDevice !== '') {
            $flags .= sprintf(' -hwaccel_device %s', escapeshellarg($this->hwaccelDevice));
        }

        if ($this->hwaccelOutputFormat !== '') {
            $flags .= sprintf(' -hwaccel_output_format %s', $this->hwaccelOutputFormat);
        }

        return $flags;
    }

    /**
     * Build FFmpeg decoder input flag (placed before -i, after hwaccel flags).
     */
    public function decoderFlags(): string
    {
        if ($this->decoder === '') {
            return '';
        }

        return sprintf('-c:v %s', $this->decoder);
    }

    /**
     * Resolve decoder for a specific source codec.
     */
    public function withDecoderForSource(string $sourceCodec): self
    {
        $decoder = $this->accelerator->decoderForCodec($sourceCodec);

        return clone($this, ['decoder' => $decoder]);
    }

    /**
     * @return array{accelerator: string, encoder: string, decoder: string, hwaccelMethod: string, hwaccelDevice: string, hwaccelOutputFormat: string, maxFrame: array{int, int}|null, maxUprightFrame: array{int, int}|null}
     */
    public function jsonSerialize(): array
    {
        return [
            'accelerator' => $this->accelerator->value,
            'encoder' => $this->encoder,
            'decoder' => $this->decoder,
            'hwaccelMethod' => $this->hwaccelMethod,
            'hwaccelDevice' => $this->hwaccelDevice,
            'hwaccelOutputFormat' => $this->hwaccelOutputFormat,
            'maxFrame' => $this->maxFrame,
            'maxUprightFrame' => $this->maxUprightFrame,
        ];
    }

    /**
     * Reconstruct from serialized array (JSON payload or cached state).
     *
     * @param array{accelerator?: string, encoder?: string, decoder?: string, hwaccelMethod?: string, hwaccelDevice?: string, hwaccelOutputFormat?: string, maxFrame?: mixed, maxUprightFrame?: mixed} $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            accelerator: HardwareAccelerator::from((string) ($data['accelerator'] ?? 'none')),
            encoder: (string) ($data['encoder'] ?? 'libx265'),
            decoder: (string) ($data['decoder'] ?? ''),
            hwaccelMethod: (string) ($data['hwaccelMethod'] ?? ''),
            hwaccelDevice: (string) ($data['hwaccelDevice'] ?? ''),
            hwaccelOutputFormat: (string) ($data['hwaccelOutputFormat'] ?? ''),
            maxFrame: self::frame($data['maxFrame'] ?? null),
            maxUprightFrame: self::frame($data['maxUprightFrame'] ?? null),
        );
    }

    /**
     * A serialized frame: a list of a positive width and height, or null for any other value.
     *
     * @return array{int, int}|null
     */
    public static function frame(mixed $value): ?array
    {
        return is_array($value) && array_is_list($value) && count($value) === 2
            && is_int($value[0]) && is_int($value[1]) && $value[0] > 0 && $value[1] > 0
            ? [$value[0], $value[1]]
            : null;
    }

    public function equals(self $other): bool
    {
        return $this->accelerator === $other->accelerator
            && $this->encoder === $other->encoder
            && $this->hwaccelDevice === $other->hwaccelDevice;
    }

    /**
     * Hardware identity fingerprint for change detection.
     * Combines accelerator + encoder so hardware swaps trigger learning reset.
     */
    public function getName(): string
    {
        return sprintf('%s/%s', $this->accelerator->value, $this->encoder);
    }
}

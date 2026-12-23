<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Domain\ValueObject\HardwareAccelerator;

/**
 * An encoder the media worker qualified for downloads, with the rate control that passed for each
 * bit depth and rate mode it covers.
 */
final readonly class DownloadEncoder
{
    public const array CODECS = ['h264', 'hevc', 'av1', 'vvc'];

    public const array BIT_DEPTHS = [8, 10];

    /** By the driver of its device, the hardware encoders measured for downloads: their rate control, their estimates and what they cost live playback. */
    private const array MEASURED = ['radeonsi' => ['h264_vaapi', 'av1_vaapi']];

    /**
     * @param string $encoder the FFmpeg encoder name
     * @param string $codec one of CODECS
     * @param string $device the device node a hardware encoder opens, empty for software and NVENC
     * @param array<int, array<string, string>> $controls by bit depth, the rate control that passed for each rate
     *        mode value: `crf`, `qp`, `cq`, `icq`, `qvbr` or `cqp` for the quality mode, `vbr` for the bitrate and size modes
     * @param string $driver the driver of the device, as driverOf() names it; empty for software
     */
    public function __construct(
        public string $encoder,
        public string $codec,
        public HardwareAccelerator $accelerator,
        public string $device,
        public array $controls,
        public string $driver = '',
    ) {
    }

    /** The driver that the VAAPI driver line of FFmpeg's log names: `radeonsi`, Mesa's for AMD GPUs, or `other`. */
    public static function driverOf(string $vaapiDriver): string
    {
        return str_starts_with($vaapiDriver, 'Mesa Gallium driver') && str_contains($vaapiDriver, '(radeonsi,') ? 'radeonsi' : 'other';
    }

    /** Whether downloads may use the encoder: a software encoder, or a hardware encoder measured on its driver. */
    public function measured(): bool
    {
        return $this->accelerator === HardwareAccelerator::None || in_array($this->encoder, self::MEASURED[$this->driver] ?? [], true);
    }

    public function covers(int $bitDepth, DownloadRateMode $mode): bool
    {
        return isset($this->controls[$bitDepth][$mode->value]);
    }

    /** libvvenc encodes only Main 10, so a VVC download is 10 bits even from an SDR source. */
    public static function outputBitDepth(string $codec, int $requestedBitDepth): int
    {
        return $codec === 'vvc' ? 10 : $requestedBitDepth;
    }

    /** The MP4 sample entry a codec takes beside FFmpeg's default: `hvc1` and `vvc1` keep the parameter sets out of the samples. */
    public static function sampleEntryTag(string $codec): ?string
    {
        return match ($codec) {
            'hevc' => 'hvc1',
            'vvc' => 'vvc1',
            default => null,
        };
    }

    /** @return array{encoder: string, codec: string, accelerator: string, device: string, controls: array<int, array<string, string>>, driver: string} */
    public function jsonSerialize(): array
    {
        return [
            'encoder' => $this->encoder,
            'codec' => $this->codec,
            'accelerator' => $this->accelerator->value,
            'device' => $this->device,
            'controls' => $this->controls,
            'driver' => $this->driver,
        ];
    }

    /** Null when a field is missing or holds a value no qualification writes. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)
            || !is_string($data['encoder'] ?? null) || preg_match('/\A[a-z0-9_]+\z/D', $data['encoder']) !== 1
            || !in_array($data['codec'] ?? null, self::CODECS, true)
            || !is_string($data['accelerator'] ?? null) || !is_string($data['device'] ?? null)
            || !is_array($data['controls'] ?? null)
            || !is_string($data['driver'] ?? null) || preg_match('/\A[a-z]*\z/D', $data['driver']) !== 1
        ) {
            return null;
        }
        $accelerator = HardwareAccelerator::tryFrom($data['accelerator']);
        $controls = self::controls($data['controls']);

        return $accelerator === null || $controls === null
            ? null
            : new self($data['encoder'], $data['codec'], $accelerator, $data['device'], $controls, $data['driver']);
    }

    /**
     * @param array<mixed> $data
     * @return array<int, array<string, string>>|null
     */
    private static function controls(array $data): ?array
    {
        foreach ($data as $bitDepth => $byMode) {
            if (!in_array($bitDepth, self::BIT_DEPTHS, true) || !is_array($byMode)) {
                return null;
            }
            foreach ($byMode as $mode => $control) {
                if (!is_string($mode) || DownloadRateMode::tryFrom($mode) === null
                    || !is_string($control) || preg_match('/\A[a-z]+\z/D', $control) !== 1
                ) {
                    return null;
                }
            }
        }

        /** @var array<int, array<string, string>> $data */
        return $data;
    }
}

<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/**
 * A Vulkan device on which a media worker's libplacebo reshaped the Dolby Vision profile 5 known-answer
 * clip to its reference picture, and the download encoders its output fed.
 *
 * lavapipe, Mesa's software rasterizer, runs on every worker. A GPU device is derived from the
 * worker's VAAPI device, so its output can also be uploaded to that device's encoders. Downloads use
 * a GPU only when its driver has been measured, for its conversion speed and for what it costs live
 * starts sharing that GPU; a worker without a measured one converts on lavapipe. lavapipe tone-maps a
 * 4K frame in about 4 CPU-seconds, so it converts pictures up to 1080p only.
 */
final readonly class LibplaceboDevice
{
    public const string LAVAPIPE = 'lavapipe';

    /** The largest picture lavapipe converts, lying or upright: the 1080p tier's frame. */
    public const array LAVAPIPE_FRAME = [1920, 1080];

    /**
     * @param string $driver `lavapipe`, `radv`, or `other` for a device whose driver its name does not tell
     * @param string $name the device as FFmpeg's Vulkan context names it
     * @param string $vaapiDevice the render node of the VAAPI device the Vulkan device is derived from;
     *        empty for lavapipe
     * @param array<string, list<int>> $encoders by download encoder, the bit depths at which it encoded
     *        libplacebo's output on this device
     */
    public function __construct(
        public string $driver,
        public string $name,
        public string $vaapiDevice,
        public array $encoders,
    ) {
    }

    /** The driver a device name FFmpeg logs belongs to. */
    public static function driverOf(string $name): string
    {
        return match (true) {
            str_contains($name, 'llvmpipe') => self::LAVAPIPE,
            preg_match('/\bRADV\b/', $name) === 1 => 'radv',
            default => 'other',
        };
    }

    public function gpu(): bool
    {
        return $this->vaapiDevice !== '';
    }

    /** Whether downloads may run libplacebo on the device: lavapipe, or a GPU whose driver was measured. */
    public function measured(): bool
    {
        return !$this->gpu() || in_array($this->driver, self::measuredGpuDrivers(), true);
    }

    /** @return list<string> the GPU drivers measured for downloads */
    private static function measuredGpuDrivers(): array
    {
        return ['radv'];
    }

    public function feeds(string $encoder, int $bitDepth): bool
    {
        return in_array($bitDepth, $this->encoders[$encoder] ?? [], true);
    }

    /** Whether the device converts a picture of the frame: a GPU any, lavapipe one within the 1080p tier's frame. */
    public function convertsFrame(int $width, int $height): bool
    {
        return $this->gpu() || (max($width, $height) <= self::LAVAPIPE_FRAME[0] && min($width, $height) <= self::LAVAPIPE_FRAME[1]);
    }

    /** The tone-mapping path a pin or a cache key names: libplacebo on the device's driver. */
    public function path(): string
    {
        return 'libplacebo-' . $this->driver;
    }

    /** @return array{driver: string, name: string, vaapiDevice: string, encoders: array<string, list<int>>} */
    public function jsonSerialize(): array
    {
        return ['driver' => $this->driver, 'name' => $this->name, 'vaapiDevice' => $this->vaapiDevice, 'encoders' => $this->encoders];
    }

    /** Null when a field is missing or holds a value no qualification writes. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)
            || !is_string($data['driver'] ?? null) || preg_match('/\A[a-z]+\z/D', $data['driver']) !== 1
            || !is_string($data['name'] ?? null) || !is_string($data['vaapiDevice'] ?? null)
            || !is_array($data['encoders'] ?? null)
        ) {
            return null;
        }
        foreach ($data['encoders'] as $encoder => $bitDepths) {
            if (!is_string($encoder) || !is_array($bitDepths) || !array_is_list($bitDepths)
                || !array_all($bitDepths, static fn (mixed $bitDepth): bool => in_array($bitDepth, DownloadEncoder::BIT_DEPTHS, true))
            ) {
                return null;
            }
        }

        /** @var array<string, list<int>> $encoders */
        $encoders = $data['encoders'];

        return new self($data['driver'], $data['name'], $data['vaapiDevice'], $encoders);
    }
}

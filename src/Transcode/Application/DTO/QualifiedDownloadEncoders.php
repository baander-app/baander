<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/**
 * The encoders a media worker qualified for downloads, the Vulkan devices it ran libplacebo on, and
 * the FFmpeg build it qualified them with.
 */
final readonly class QualifiedDownloadEncoders
{
    /**
     * @param string $ffmpegBuild the xxh128 digest of the FFmpeg binary
     * @param list<DownloadEncoder> $encoders
     * @param list<LibplaceboDevice> $libplacebo
     */
    public function __construct(
        public string $ffmpegBuild,
        public array $encoders,
        public array $libplacebo = [],
    ) {
    }

    /**
     * The encoders that make downloads of the codec at the bit depth in the rate mode, in the order the
     * worker prefers them: those that were measured, and with a libplacebo device those it feeds.
     *
     * @return list<DownloadEncoder>
     */
    public function covering(string $codec, int $bitDepth, DownloadRateMode $mode, ?LibplaceboDevice $device = null): array
    {
        return array_values(array_filter(
            $this->encoders,
            static fn (DownloadEncoder $encoder): bool => $encoder->codec === $codec
                && $encoder->measured()
                && $encoder->covers($bitDepth, $mode)
                && ($device === null || $device->feeds($encoder->encoder, $bitDepth)),
        ));
    }

    /** The device downloads run libplacebo on: a measured GPU, otherwise lavapipe; null when the worker has neither. */
    public function libplaceboDevice(): ?LibplaceboDevice
    {
        return array_find($this->libplacebo, static fn (LibplaceboDevice $device): bool => $device->gpu() && $device->measured())
            ?? array_find($this->libplacebo, static fn (LibplaceboDevice $device): bool => !$device->gpu());
    }

    /**
     * The tone-mapping path the worker's downloads take, which estimates are cached under: libplacebo on
     * its device, or the software chain when it has none.
     */
    public function toneMapPath(): string
    {
        return $this->libplaceboDevice()?->path() ?? 'software';
    }

    /** @return array{ffmpegBuild: string, encoders: list<array<string, mixed>>, libplacebo: list<array<string, mixed>>} */
    public function jsonSerialize(): array
    {
        return [
            'ffmpegBuild' => $this->ffmpegBuild,
            'encoders' => array_map(static fn (DownloadEncoder $encoder): array => $encoder->jsonSerialize(), $this->encoders),
            'libplacebo' => array_map(static fn (LibplaceboDevice $device): array => $device->jsonSerialize(), $this->libplacebo),
        ];
    }

    /** Null when the build digest is malformed or an encoder or device entry is unreadable. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)
            || !is_string($data['ffmpegBuild'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D', $data['ffmpegBuild']) !== 1
            || !is_array($data['encoders'] ?? null) || !array_is_list($data['encoders'])
            || !is_array($data['libplacebo'] ?? null) || !array_is_list($data['libplacebo'])
        ) {
            return null;
        }
        $encoders = array_map(DownloadEncoder::fromArray(...), $data['encoders']);
        $devices = array_map(LibplaceboDevice::fromArray(...), $data['libplacebo']);

        return in_array(null, $encoders, true) || in_array(null, $devices, true) ? null : new self($data['ffmpegBuild'], $encoders, $devices);
    }
}

<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** The encoders a media worker qualified for downloads, and the FFmpeg build it qualified them with. */
final readonly class QualifiedDownloadEncoders
{
    /**
     * @param string $ffmpegBuild the xxh128 digest of the FFmpeg binary
     * @param list<DownloadEncoder> $encoders
     */
    public function __construct(
        public string $ffmpegBuild,
        public array $encoders,
    ) {
    }

    /** @return array{ffmpegBuild: string, encoders: list<array<string, mixed>>} */
    public function jsonSerialize(): array
    {
        return [
            'ffmpegBuild' => $this->ffmpegBuild,
            'encoders' => array_map(static fn (DownloadEncoder $encoder): array => $encoder->jsonSerialize(), $this->encoders),
        ];
    }

    /** Null when the build digest is malformed or an encoder entry is unreadable. */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)
            || !is_string($data['ffmpegBuild'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/D', $data['ffmpegBuild']) !== 1
            || !is_array($data['encoders'] ?? null) || !array_is_list($data['encoders'])
        ) {
            return null;
        }
        $encoders = array_map(DownloadEncoder::fromArray(...), $data['encoders']);

        return in_array(null, $encoders, true) ? null : new self($data['ffmpegBuild'], $encoders);
    }
}

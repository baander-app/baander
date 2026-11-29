<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

use App\Transcode\Domain\ValueObject\SubtitleTrackInfo;
use App\Transcode\Domain\ValueObject\VideoProbeResult;

final readonly class VideoSubtitleMetadata
{
    /**
     * @param list<array{language: string, codec: string, title: string, isDefault: bool, index: int, isForced: bool, isSdh: bool, isText: bool}> $tracks
     * @param list<array{index: int, filename: string, mimeType: string, codec: string}> $fonts
     */
    private function __construct(
        public array $tracks,
        public array $fonts,
    ) {}

    /** @param array<string, mixed> $probe */
    public static function fromSerialized(array $probe): self
    {
        $result = VideoProbeResult::fromSerialized($probe);
        $tracks = array_map(static fn (SubtitleTrackInfo $track): array => [
            ...$track->jsonSerialize(),
            'isText' => $track->isText(),
        ], $result->subtitleStreams);

        return new self($tracks, $result->fontAttachments);
    }
}

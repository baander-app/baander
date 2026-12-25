<?php

declare(strict_types=1);

namespace App\Transcode\Application\Command;

final readonly class PrepareTimelinePreview
{
    /** @param array{primaries: string, transfer: string, matrix: string}|null $hdr the colours of an HDR film, null for any other */
    public function __construct(
        public string $path,
        public string $identity,
        public float $duration,
        public float $origin,
        public string $sourceHash,
        public int $videoStreamIndex,
        public ?array $hdr,
    ) {
    }
}

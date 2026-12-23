<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/** A download's subtitles in its work directory. */
final readonly class DownloadSubtitleFiles
{
    /** @param list<MuxTrack> $tracks the text tracks the file carries, on its timeline, the default first */
    public function __construct(
        public array $tracks = [],
        public ?DownloadBurnIn $burnIn = null,
    ) {
    }
}

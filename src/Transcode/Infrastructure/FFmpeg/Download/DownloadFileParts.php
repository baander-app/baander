<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/** What a download's file carries beside its video and chapters, as files in its work directory and tags. */
final readonly class DownloadFileParts
{
    /**
     * @param list<MuxTrack> $audio the audio tracks' MP4 files, the primary track first
     * @param list<MuxTrack> $subtitles the text subtitle tracks' WebVTT files on the video's timeline, at most one of them the default
     * @param array<string, string> $tags by name from OfflineMuxer::TAGS
     * @param ?string $cover the poster's JPEG, PNG or WebP file
     */
    public function __construct(
        public array $audio = [],
        public array $subtitles = [],
        public array $tags = [],
        public ?string $cover = null,
    ) {
    }

    /**
     * The bytes the subtitle tracks and the cover add to the file. A cue's WebVTT is about as long as
     * its `mov_text` sample and index entry.
     */
    public function otherBytes(): int
    {
        $files = [...array_column($this->subtitles, 'path'), ...($this->cover === null ? [] : [$this->cover])];

        return array_map(filesize(...), $files) |> array_sum(...) |> intval(...);
    }
}

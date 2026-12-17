<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/** An audio or subtitle file in a download's work directory, with the tags its track carries. */
final readonly class MuxTrack
{
    /**
     * @param string $path an audio track's MP4, or a subtitle track's WebVTT file
     * @param string $language the track's ISO 639-2 language code
     */
    public function __construct(
        public string $path,
        public string $language = 'und',
        public string $title = '',
        public bool $default = false,
    ) {
    }
}

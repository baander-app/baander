<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

/** An audio or subtitle file in a download's work directory, with the tags its track carries. */
final readonly class MuxTrack
{
    /**
     * @param string $path an audio track's MP4, or a subtitle track's WebVTT file on the download's timeline
     * @param string $language the track's ISO 639-2 language code
     * @param bool $forced whether a subtitle track holds only what every viewer needs, such as signs
     * @param bool $hearingImpaired whether a subtitle track also describes sounds
     */
    public function __construct(
        public string $path,
        public string $language = 'und',
        public string $title = '',
        public bool $default = false,
        public bool $forced = false,
        public bool $hearingImpaired = false,
    ) {
    }
}

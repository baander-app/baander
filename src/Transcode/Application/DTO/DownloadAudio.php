<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** What a download makes of an audio track: a copy where MP4 carries its codec, or AAC at a rate that follows its channels. */
final class DownloadAudio
{
    /** The audio codecs an MP4 file carries, by FFmpeg codec name: a track in another codec is converted. */
    public const array MP4_CODECS = ['aac', 'ac3', 'eac3', 'flac', 'opus', 'mp3', 'alac'];

    /** The rate a track of this many channels is converted at, in bits per second; more than two become 5.1. */
    public static function aacBitrate(int $channels): int
    {
        return $channels > 2 ? 384_000 : 192_000;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\SpokenAudio;

/** Writes small MP3 files whose audio is silent and differs in bytes that no decoder reads. */
final class SpokenMp3
{
    /** MPEG 1, layer III, 64 kbit/s, 48 kHz, mono: 24 milliseconds in 192 bytes. */
    private const string FRAME_HEADER = "\xFF\xFB\x54\xC0";
    private const int FRAME_BYTES = 192;
    public const int FRAME_MS = 24;

    /** The ID3v2 frames of the tags. */
    private const array FRAMES = [
        'album' => 'TALB', 'title' => 'TIT2', 'artist' => 'TPE1', 'albumArtist' => 'TPE2', 'composer' => 'TCOM',
        'track' => 'TRCK', 'disc' => 'TPOS', 'date' => 'TDRC', 'released' => 'TDRL', 'guid' => 'TGID', 'description' => 'TDES', 'feed' => 'WFED', 'comment' => 'COMM',
    ];

    /**
     * @param string                    $audio    two files have the same audio when this and their lengths are equal
     * @param array<string, string|int> $tags     by the names above
     * @param list<string>              $chapters titles, of chapters of 600 milliseconds
     */
    public static function bytes(string $audio, array $tags = [], int $milliseconds = 2400, ?string $picture = null, array $chapters = []): string
    {
        // The side information of 17 bytes is zero, so the granules hold no data and the rest is padding.
        $digest = hash('sha256', $audio, true);
        $padding = str_pad(substr($digest, 0, 16), self::FRAME_BYTES - 21, "\x55");
        $stream = str_repeat(self::FRAME_HEADER . str_repeat("\0", 17) . $padding, intdiv($milliseconds, self::FRAME_MS));

        return self::tag($tags, $picture, $chapters) . $stream;
    }

    /**
     * @param array<string, string|int> $tags
     * @param list<string>              $chapters
     */
    private static function tag(array $tags, ?string $picture, array $chapters): string
    {
        $frames = '';
        foreach ($tags as $name => $value) {
            $frames .= self::frame(self::FRAMES[$name], match ($name) {
                // A frame that holds an address has no byte for the encoding, and a comment has a language and a name.
                'feed' => $value,
                'comment' => "\x03eng\0" . $value,
                default => "\x03" . $value,
            });
        }
        foreach ($chapters as $index => $title) {
            $frames .= self::frame('CHAP', "c{$index}\0" . pack('N4', $index * 600, ($index + 1) * 600, 0xFFFFFFFF, 0xFFFFFFFF) . self::frame('TIT2', "\x03" . $title));
        }
        if ($picture !== null) {
            $frames .= self::frame('APIC', "\x03image/jpeg\0\x03\0" . $picture);
        }

        return $frames === '' ? '' : "ID3\x04\0\0" . self::syncSafe(strlen($frames)) . $frames;
    }

    private static function frame(string $id, string $data): string
    {
        return $id . self::syncSafe(strlen($data)) . "\0\0" . $data;
    }

    private static function syncSafe(int $size): string
    {
        return pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127);
    }
}

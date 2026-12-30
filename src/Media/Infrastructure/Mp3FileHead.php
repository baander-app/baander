<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\Port\Mp3PlacesInterface;
use App\Shared\Application\Service\OpenedFile;

/**
 * Reads the first frame of an MP3 file. Encoders keep the length in it and name it `Info` for a
 * constant bit rate and `Xing` or `VBRI` for a variable one; FFprobe reports neither name.
 */
final readonly class Mp3FileHead implements Mp3PlacesInterface
{
    private const int TAG_HEADER = 10;
    private const int TAG_HAS_FOOTER = 0x10;
    /** Programs that do not know a tag put theirs before it. A chain of empty ones would hold up the web server. */
    private const int MOST_TAGS = 8;
    /** Behind the tags, for padding before the first frame. */
    private const int SEARCHED = 65_536;
    private const int FRAME_HEADER = 4;
    private const int MPEG_1 = 3;
    private const int MPEG_RESERVED = 1;
    private const int LAYER_3 = 1;
    private const int MONO = 3;
    private const array KILOBITS = [
        [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
        [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
    ];
    private const array RATES = [0 => [11025, 12000, 8000], 2 => [22050, 24000, 16000], 3 => [44100, 48000, 32000]];

    public function areInexact(string $path): bool
    {
        $file = OpenedFile::at($path);

        return $file !== null && $this->nameOfFirstFrame($file->stream) !== 'Info';
    }

    /** @param resource $stream */
    private function nameOfFirstFrame(mixed $stream): ?string
    {
        $offset = $tags = 0;
        while (($tag = $this->read($stream, $offset, self::TAG_HEADER)) !== '' && str_starts_with($tag, 'ID3') && strlen($tag) === self::TAG_HEADER) {
            if (++$tags > self::MOST_TAGS) {
                return null;
            }
            // Seven bits of each byte, so that no size looks like the beginning of a frame.
            [, $a, $b, $c, $d] = unpack('C4', $tag, 6);
            $offset += self::TAG_HEADER + ($a << 21 | $b << 14 | $c << 7 | $d)
                + ((ord($tag[5]) & self::TAG_HAS_FOOTER) !== 0 ? self::TAG_HEADER : 0);
        }
        $bytes = $this->read($stream, $offset, self::SEARCHED);
        for ($at = strpos($bytes, "\xFF"); $at !== false; $at = strpos($bytes, "\xFF", $at + 1)) {
            $frame = self::frame($bytes, $at);
            // Two bytes of padding can look like a header; the frame behind a real one begins where it ends.
            if ($frame !== null && self::frame($bytes, $at + $frame['length']) !== null) {
                return substr($bytes, $at + self::FRAME_HEADER + $frame['sideInformation'], 4);
            }
        }

        return null;
    }

    /** @return array{length: int, sideInformation: int}|null */
    private static function frame(string $bytes, int $at): ?array
    {
        if ($at + self::FRAME_HEADER > strlen($bytes)) {
            return null;
        }
        [, $sync, $format, $rates, $mode] = unpack('C4', $bytes, $at);
        $version = $format >> 3 & 3;
        $bitrate = $rates >> 4;
        $rate = $rates >> 2 & 3;
        if ($sync !== 0xFF || ($format & 0xE0) !== 0xE0 || $version === self::MPEG_RESERVED || ($format >> 1 & 3) !== self::LAYER_3
            || $bitrate === 0 || $bitrate === 15 || $rate === 3) {
            return null;
        }
        $first = $version === self::MPEG_1;
        $isMono = ($mode >> 6) === self::MONO;

        return [
            'length' => intdiv(($first ? 144_000 : 72_000) * self::KILOBITS[(int) $first][$bitrate], self::RATES[$version][$rate]) + ($rates >> 1 & 1),
            'sideInformation' => $first ? ($isMono ? 17 : 32) : ($isMono ? 9 : 17),
        ];
    }

    /** @param resource $stream */
    private function read(mixed $stream, int $offset, int $length): string
    {
        return fseek($stream, $offset) === 0 ? (string) stream_get_contents($stream, $length) : '';
    }
}

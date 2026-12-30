<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests;

use Baander\MediaMetadata\Reader\AacReader;
use Baander\MediaMetadata\Reader\FlacReader;
use Baander\MediaMetadata\Reader\Id3Reader;
use Baander\MediaMetadata\Reader\Mp4Reader;
use Baander\MediaMetadata\Reader\OggReader;
use Baander\MediaMetadata\Reader\WavReader;
use Baander\MediaMetadata\Tests\Support\ChunkedStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** Bånder reads a file through a stream of its own, and a cover makes its tags longer than that gives in one read. */
final class LargeTagsTest extends TestCase
{
    private const int LENGTH = 40_000;

    /** @param class-string $reader */
    #[DataProvider('files')]
    public function testReadsTagsThatAreLongerThanTheBufferOfAStream(string $reader, string $bytes): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'baander-large-');
        file_put_contents($path, $bytes);

        try {
            $album = new $reader(new NullLogger())->read(ChunkedStream::url($path))->getAlbum();
        } finally {
            unlink($path);
        }

        self::assertSame(self::LENGTH, strlen((string) $album));
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function files(): iterable
    {
        $album = str_repeat('a', self::LENGTH);
        $syncSafe = static fn (int $size): string => pack('C4', $size >> 21 & 127, $size >> 14 & 127, $size >> 7 & 127, $size & 127);
        $id3 = 'TALB' . $syncSafe(self::LENGTH + 1) . "\0\0\x03" . $album;
        $id3 = "ID3\x04\0\0" . $syncSafe(strlen($id3)) . $id3;
        $comments = pack('VV', 0, 1) . pack('V', self::LENGTH + 6) . 'ALBUM=' . $album;
        $atom = static fn (string $type, string $data): string => pack('N', strlen($data) + 8) . $type . $data;

        yield 'MP3' => [Id3Reader::class, $id3 . "\xFF\xFB\x54\xC0"];
        yield 'AAC' => [AacReader::class, $id3 . "\xff\xf1\x50\x80\x01\x7f\xfcdata"];
        yield 'WAV' => [WavReader::class, 'RIFF' . pack('V', strlen($id3) + 12) . 'WAVEid3 ' . pack('V', strlen($id3)) . $id3];
        $size = pack('N', strlen($comments));
        yield 'FLAC' => [FlacReader::class, "fLaC\0\0\0\x22" . str_repeat("\0", 34) . "\x84" . substr($size, 1) . $comments];
        $list = $atom('data', pack('NN', 1, 0) . $album);
        foreach (["\xA9alb", 'ilst', 'meta', 'udta', 'moov'] as $type) {
            $list = $atom($type, ($type === 'meta' ? pack('N', 0) : '') . $list);
        }
        yield 'M4A' => [Mp4Reader::class, $list];

        $segments = str_split("\x03vorbis" . $comments, 255);
        yield 'Ogg' => [OggReader::class, "OggS\0\x02" . str_repeat("\0", 8) . pack('VVV', 1, 0, 0) . chr(count($segments))
            . implode('', array_map(static fn (string $segment): string => chr(strlen($segment)), $segments)) . implode('', $segments)];
    }
}

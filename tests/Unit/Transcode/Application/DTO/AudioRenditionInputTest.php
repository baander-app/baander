<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO;

use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\Port\AudioRenditionFormat;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AudioRenditionInputTest extends TestCase
{
    public function testTheRuntimeKeyIsThirtyTwoHexAndStableForTheSameRendition(): void
    {
        $first = $this->input('movie-a.flac');
        $same = $this->input('movie-a.flac');
        $other = $this->input('movie-b.flac');

        self::assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/D', $first->key());
        self::assertMatchesRegularExpression(AudioRenditionInput::KEY_PATTERN, $first->key());
        self::assertSame($first->key(), $same->key());
        self::assertNotSame($first->key(), $other->key());
    }

    public function testACopySourceSignatureNamesTheStreamAndAThirtyTwoHexDigest(): void
    {
        $signature = AudioRenditionInput::copySourceSignature('/library/movie.mkv', '0123456789abcdef', 2, 1700000000, 4096);

        self::assertMatchesRegularExpression('/\Acopy-aac-mp4-2-[a-f0-9]{32}\.m4a\z/D', $signature);
        self::assertNotSame($signature, AudioRenditionInput::copySourceSignature('/library/movie.mkv', '0123456789abcdef', 2, 1700000001, 4096));
    }

    public function testOnlyAacAndMp3AreCopied(): void
    {
        $copy = static fn (AudioRenditionFormat $codec): AudioRenditionInput => new AudioRenditionInput(
            'part-1', 'copy.m4a', '/library/part 1.mp3', $codec, null, '/output', 'copy', 0, 'mp4', '0123456789abcdef',
        );

        self::assertNotSame($copy(AudioRenditionFormat::Mp3)->key(), $copy(AudioRenditionFormat::Aac)->key());
        self::assertStringStartsWith('copy-mp3-mp4-0-', AudioRenditionInput::copySourceSignature('/library/part 1.mp3', '0123456789abcdef', 0, 1700000000, 4096, AudioRenditionFormat::Mp3));
        $this->expectException(InvalidArgumentException::class);
        $copy(AudioRenditionFormat::Opus);
    }

    private function input(string $signature): AudioRenditionInput
    {
        return new AudioRenditionInput('track-1', $signature, '/library/song.flac', AudioRenditionFormat::Aac, 192, '/output');
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Application\DTO;

use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\Port\AudioRenditionFormat;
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

    private function input(string $signature): AudioRenditionInput
    {
        return new AudioRenditionInput('track-1', $signature, '/library/song.flac', AudioRenditionFormat::Aac, 192, '/output');
    }
}

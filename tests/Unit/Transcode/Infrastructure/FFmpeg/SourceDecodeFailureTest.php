<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Infrastructure\FFmpeg\SourceDecodeFailure;
use PHPUnit\Framework\TestCase;

final class SourceDecodeFailureTest extends TestCase
{
    public function testOnlySourceDecodeDiagnosticsArePermanent(): void
    {
        self::assertTrue(SourceDecodeFailure::matches(1, 'Error opening input: Invalid data found when processing input'));
        self::assertTrue(SourceDecodeFailure::matches(1, 'Error while decoding stream #0:0: corrupt data'));
        self::assertTrue(SourceDecodeFailure::matches(1, "Stream map '0:v:0' matches no streams."));
        self::assertFalse(SourceDecodeFailure::matches(-1, 'Media execution stopped.'));
        self::assertFalse(SourceDecodeFailure::matches(1, 'Connection timed out'));
        self::assertFalse(SourceDecodeFailure::matches(127, 'ffmpeg: command not found'));
        self::assertFalse(SourceDecodeFailure::matches(1, 'Unknown encoder chromaprint'));
        self::assertFalse(SourceDecodeFailure::matches(0, 'Error while decoding stream'));
    }
}

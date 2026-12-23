<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\CodecLevel;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CodecLevelTest extends TestCase
{
    public function testTheHighestPeakIsTheOneTheHighestLevelAllows(): void
    {
        $highest = static fn (string $codec): int => CodecLevel::highestPeakBitrate($codec, 1920, 1080, 23.976);

        self::assertSame([1_000_000_000, 240_000_000, 160_000_000, 320_000_000], array_map($highest, ['h264', 'hevc', 'av1', 'vvc']));
        foreach (['h264' => 62, 'hevc' => 186, 'av1' => 18, 'vvc' => 105] as $codec => $level) {
            $peak = $highest($codec);
            self::assertSame($level, CodecLevel::of($codec, 1920, 1080, 23.976, $peak));
        }
        $this->expectException(InvalidArgumentException::class);
        CodecLevel::highestPeakBitrate('hevc', 16_384, 8_640, 23.976);
    }

    #[DataProvider('levels')]
    public function testTheLowestLevelHoldsTheFrameTheRateAndThePeak(string $codec, int $width, int $height, float $frameRate, ?int $peak, int $level): void
    {
        self::assertSame($level, CodecLevel::of($codec, $width, $height, $frameRate, $peak));
    }

    /** @return iterable<string, array{string, int, int, float, ?int, int}> */
    public static function levels(): iterable
    {
        yield 'H.264 below the floor' => ['h264', 320, 180, 23.976, null, 30];
        yield 'H.264 720p at 30 fps' => ['h264', 1280, 720, 30.0, null, 31];
        yield 'H.264 1080p at 24 fps' => ['h264', 1920, 1080, 23.976, null, 40];
        yield 'H.264 1080p with a 30 Mbit/s peak' => ['h264', 1920, 1080, 23.976, 30_000_000, 41];
        yield 'H.264 1080p at 60 fps' => ['h264', 1920, 1080, 60.0, null, 42];
        yield 'H.264 2160p at 24 fps' => ['h264', 3840, 2160, 24.0, null, 51];
        yield 'HEVC 1080p at 24 fps' => ['hevc', 1920, 1080, 23.976, null, 120];
        yield 'HEVC 1080p at 50 fps' => ['hevc', 1920, 1080, 50.0, null, 123];
        yield 'HEVC 1080p with a 15 Mbit/s peak' => ['hevc', 1920, 1080, 23.976, 15_000_000, 123];
        yield 'HEVC 2160p at 24 fps' => ['hevc', 3840, 2160, 23.976, null, 150];
        yield 'HEVC 2160p at 60 fps' => ['hevc', 3840, 2160, 60.0, null, 153];
        yield 'AV1 1080p at 24 fps' => ['av1', 1920, 1080, 23.976, null, 8];
        yield 'AV1 2160p at 24 fps' => ['av1', 3840, 2160, 23.976, null, 12];
        yield 'AV1 2160p with a 35 Mbit/s peak' => ['av1', 3840, 2160, 23.976, 35_000_000, 13];
        yield 'VVC 720p at 30 fps' => ['vvc', 1280, 720, 30.0, null, 51];
        yield 'VVC 1080p at 24 fps' => ['vvc', 1920, 1080, 23.976, null, 64];
        yield 'VVC 1080p with a 15 Mbit/s peak' => ['vvc', 1920, 1080, 23.976, 15_000_000, 67];
        yield 'VVC 2160p with a 30 Mbit/s peak' => ['vvc', 3840, 2160, 23.976, 30_000_000, 83];
        yield 'VVC 8K at 30 fps' => ['vvc', 7680, 4320, 30.0, null, 96];
        yield 'VVC 8K at 30 fps with a 70 Mbit/s peak' => ['vvc', 7680, 4320, 30.0, 70_000_000, 99];
        yield 'VVC 8K at 60 fps' => ['vvc', 7680, 4320, 60.0, null, 99];
        yield 'VVC 8K at 120 fps' => ['vvc', 7680, 4320, 120.0, null, 102];
        yield 'VVC 8K at 120 fps with a 300 Mbit/s peak' => ['vvc', 7680, 4320, 120.0, 300_000_000, 105];
    }

    public function testAPeakAboveEveryLevelIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CodecLevel::of('hevc', 1920, 1080, 24.0, 300_000_000);
    }
}

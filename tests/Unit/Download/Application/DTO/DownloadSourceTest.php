<?php

declare(strict_types=1);

namespace App\Tests\Unit\Download\Application\DTO;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Download\Application\DTO\DownloadSource;
use App\Download\Domain\Model\DownloadSelection;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Model\SourcePin;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadSourceTest extends TestCase
{
    public function testASizeIsComputedFromTheRateAndTheLengthTheTargetOrTheSourceFile(): void
    {
        $source = self::source(1500.0);

        self::assertSame(4096, $source->computedBytes(DownloadSelection::original()));
        self::assertSame(750_000_000, $source->computedBytes(self::selection(RateMode::Bitrate, 4_000_000)));
        self::assertSame(700_000_000, $source->computedBytes(self::selection(RateMode::Size, 700_000_000)));
        self::assertNull($source->computedBytes(self::selection(RateMode::Quality, 3)));
        self::assertSame(PHP_INT_MAX, $source->computedBytes(self::selection(RateMode::Bitrate, PHP_INT_MAX)), 'A size beyond an integer stays a size.');
    }

    /** @return iterable<string, array{RateMode, int, list<int>, list<int>, bool}> the rate, the audio streams, the copied ones, and whether video fits beside them */
    public static function rates(): iterable
    {
        // 1,000 seconds of stereo AAC at 192 kbit/s are 24,000,000 bytes, and the encode keeps back 1 % of the target.
        yield 'a size the converted audio alone takes' => [RateMode::Size, 24_000_000, [1], [], false];
        yield 'a size whose last percent the encode keeps back' => [RateMode::Size, 24_242_424, [1], [], false];
        yield 'a size just above it' => [RateMode::Size, 24_242_426, [1], [], true];
        yield 'a bitrate the converted audio alone takes' => [RateMode::Bitrate, 192_000, [1], [], false];
        yield 'a bitrate above it' => [RateMode::Bitrate, 200_000, [1], [], true];
        yield 'surround sound converts at twice the rate' => [RateMode::Bitrate, 380_000, [2], [], false];
        yield 'every track counts' => [RateMode::Bitrate, 570_000, [1, 2], [], false];
        yield 'a copied track keeps its own rate' => [RateMode::Bitrate, 600_000, [2], [2], false];
        yield 'the same track converted' => [RateMode::Bitrate, 600_000, [2], [], true];
        yield 'a copied track whose rate the probe does not know' => [RateMode::Bitrate, 192_000, [3], [3], false];
        yield 'no audio at all' => [RateMode::Bitrate, 1_000, [], [], true];
        yield 'a quality level has no budget' => [RateMode::Quality, 1, [1, 2, 3], [], true];
    }

    /**
     * @param list<int> $audio
     * @param list<int> $copied
     */
    #[DataProvider('rates')]
    public function testARateOrASizeHasToHoldMoreThanTheAudioTracks(RateMode $mode, int $rate, array $audio, array $copied, bool $fits): void
    {
        self::assertSame($fits, self::source(1000.0)->leavesRoomForVideo(self::selection($mode, $rate, $audio, $copied)));
    }

    public function testATargetSizeIsNotJudgedWithoutTheSourcesLength(): void
    {
        self::assertTrue(self::source(null)->leavesRoomForVideo(self::selection(RateMode::Size, 1)));
    }

    /**
     * @param list<int> $audio
     * @param list<int> $copied
     */
    private static function selection(RateMode $mode, int $rate, array $audio = [1], array $copied = []): DownloadSelection
    {
        return DownloadSelection::converted('720p', 'h264', $mode, $rate, $audio, copiedAudioStreams: $copied);
    }

    private static function source(?float $duration): DownloadSource
    {
        return new DownloadSource(
            new VideoSourceMetadata(
                Uuid::v7(),
                new PublicId()->toString(),
                '/media/film.mkv',
                'film.mkv',
                4096,
                'video/x-matroska',
                'hash',
                'matroska,webm',
                'h264',
                0,
                [
                    ['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'bitrate' => 128_000],
                    ['streamIndex' => 2, 'codec' => 'ac3', 'channels' => 6, 'bitrate' => 640_000],
                    ['streamIndex' => 3, 'codec' => 'aac', 'channels' => 2, 'bitrate' => 0],
                ],
                1920,
                1080,
                24.0,
                $duration,
            ),
            new SourcePin('hash', 4096, 1_765_000_000),
        );
    }
}

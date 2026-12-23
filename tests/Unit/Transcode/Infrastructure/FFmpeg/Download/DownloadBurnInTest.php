<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadBurnIn;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DownloadBurnInTest extends TestCase
{
    /** @return iterable<string, array{array{int, int}, DownloadVideo, array{int, int, int, int}}> a canvas, the video, and the width, height, left and top it is drawn at */
    public static function placements(): iterable
    {
        yield 'a canvas the size of the source covers it' => [[1920, 1080], self::video(1920, 1080), [1920, 1080, 0, 0]];
        yield 'also in a smaller frame' => [[1920, 1080], self::video(1920, 1080, tier: QualityTier::p720()), [1280, 720, 0, 0]];
        yield 'a 1080p canvas over a film cropped to 800 lines' => [[1920, 1080], self::video(1920, 800), [1422, 800, 248, 0]];
        yield 'a 1080p canvas over a 4K film' => [[1920, 1080], self::video(3840, 2160), [3840, 2160, 0, 0]];
        yield 'a 1080p canvas over a film cropped to 1440 columns' => [[1920, 1080], self::video(1440, 1080), [1440, 810, 0, 134]];
        yield 'a square-pixel canvas over an anamorphic film' => [[1920, 1080], self::video(1440, 1080, new SourcePicture(4, 3)), [1440, 1080, 0, 0]];
        yield 'the same film with square pixels' => [[1920, 1080], self::video(1440, 1080, new SourcePicture(4, 3), QualityTier::p720()), [1280, 720, 0, 0]];
    }

    /**
     * @param array{int, int} $canvas
     * @param array{int, int, int, int} $placement
     */
    #[DataProvider('placements')]
    public function testACanvasLiesWholeInThePicture(array $canvas, DownloadVideo $video, array $placement): void
    {
        self::assertSame($placement, new DownloadBurnIn('key', '/work/subtitle.mkv', canvas: $canvas)->placement($canvas, $video));
    }

    public function testADvdsCanvasCoversTheFrameWhateverItsSize(): void
    {
        self::assertSame([720, 480, 0, 0], new DownloadBurnIn('key', '/work/subtitle.mkv', canvas: [720, 576], coversFrame: true)->placement([720, 576], self::video(720, 480)));
    }

    /** @return iterable<string, array{DownloadBurnIn}> */
    public static function burnIns(): iterable
    {
        yield 'text' => [new DownloadBurnIn('key', '/work/subtitle.ass')];
        yield 'images' => [new DownloadBurnIn('key', '/work/subtitle.mkv', canvas: [1920, 1080])];
    }

    #[DataProvider('burnIns')]
    public function testAVaapiEncodersPictureIsUploadedOnceTheSubtitleIsDrawn(DownloadBurnIn $burnIn): void
    {
        $encoder = new DownloadEncoder('hevc_vaapi', 'hevc', HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [8 => ['quality' => 'cqp']]);
        $command = new DownloadCommandBuilder()->chunk(self::video(1920, 1080, encoder: $encoder)->withBurnIn($burnIn), new Chunk(1, 120_000_000, 2880, 120_000_000), ChunkRate::quality(24.0), '/work/chunk.mp4', 2);
        $option = $burnIn->canvas === null ? '-vf' : '-filter_complex';
        $filters = $command[array_search($option, $command, true) + 1];

        self::assertSame(1, substr_count($filters, 'hwupload'));
        self::assertGreaterThan(strpos($filters, $burnIn->canvas === null ? 'subtitles=' : 'overlay='), strpos($filters, 'format=nv12,hwupload'));
    }

    private static function video(int $width, int $height, SourcePicture $picture = new SourcePicture(), ?QualityTier $tier = null, ?DownloadEncoder $encoder = null): DownloadVideo
    {
        return new DownloadVideo(
            VideoSourceInput::file('/media/movies/Heat.mkv'),
            new VideoProbeResult(7200.0, $width, $height, 23.976, null, 'tv', 'yuv420p', 0, 'h264', 2, 'aac', 48_000, false),
            $picture,
            $encoder ?? new DownloadEncoder('libx264', 'h264', HardwareAccelerator::None, '', [8 => ['quality' => 'crf']]),
            8,
            false,
            $tier,
        );
    }
}

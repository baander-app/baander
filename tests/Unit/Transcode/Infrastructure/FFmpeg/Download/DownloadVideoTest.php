<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DownloadVideoTest extends TestCase
{
    public function testADiscTitleThatFFmpegReadsInPartIsRefused(): void
    {
        $title = self::video(VideoSourceInput::disc('/media/movies/Heat.iso', DiscTitle::fromKey('dvd:title:21')), 390.6);

        $title->assertReadWhole(390.5);
        $title->assertReadWhole(352.0);

        $this->expectExceptionObject(new RuntimeException('FFmpeg reads only 20.9 of the disc title\'s 390.6 seconds, as of a title that jumps between its parts.'));
        $title->assertReadWhole(20.854);
    }

    public function testAFileKeepsWhatItHolds(): void
    {
        self::video(VideoSourceInput::file('/media/movies/Heat.mkv'), 390.6)->assertReadWhole(20.854);

        $this->expectNotToPerformAssertions();
    }

    private static function video(VideoSourceInput $source, float $duration): DownloadVideo
    {
        $probe = new VideoProbeResult(
            duration: $duration,
            width: 720,
            height: 480,
            framerate: 30_000 / 1001,
            colorSpace: ColorSpace::bt709(),
            colorRange: 'tv',
            pixFmt: 'yuv420p',
            videoBitrate: 0,
            videoCodec: 'mpeg2video',
            audioChannels: 2,
            audioCodec: 'ac3',
            audioSampleRate: 48_000,
            isInterlaced: true,
        );

        return new DownloadVideo($source, $probe, new SourcePicture(), new DownloadEncoder('libx265', 'hevc', HardwareAccelerator::None, '', [8 => ['quality' => 'crf']]), 8, false);
    }
}

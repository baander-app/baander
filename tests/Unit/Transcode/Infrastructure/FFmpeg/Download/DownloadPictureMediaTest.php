<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A download's picture rules on generated sources: deinterlacing, kept frame rates and square pixels. */
final class DownloadPictureMediaTest extends TestCase
{
    use DownloadMedia;

    /** The filter that shows a picture as the display matrix of that many degrees does. */
    private const array TURNS = [90 => 'transpose=cclock', 180 => 'hflip,vflip', 270 => 'transpose=clock'];

    public function testAnInterlacedSourceIsDeinterlacedFrameForFrame(): void
    {
        $source = $this->work . '/interlaced.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=720x576:r=50:d=1', '-vf', 'interlace=scan=tff,setfield=tff',
            '-c:v', 'libx264', '-flags', '+ildct+ilme', '-pix_fmt', 'yuv420p', $source,
        ]);
        $video = $this->video($source, 'libx264');

        self::assertTrue($video->probe->isInterlaced);
        $command = new DownloadCommandBuilder()->chunk($video, $this->encode($video)->plan->chunks[0], ChunkRate::quality(23.0), $this->work . '/chunk.mp4', 2);
        self::assertStringContainsString('bwdif=mode=send_frame', $command[array_search('-vf', $command, true) + 1]);
        $stream = self::probe($this->join('h264'), ['-count_frames', '-show_streams'])['streams'][0];
        self::assertSame(['progressive', '25/1', '25'], [$stream['field_order'], $stream['r_frame_rate'], $stream['nb_read_frames']]);
    }

    public function testAFiftyFrameSourceKeepsFiftyFrames(): void
    {
        $source = $this->work . '/fifty.mkv';
        self::ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=s=640x360:r=50:d=1', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $source]);
        $this->encode($this->video($source, 'libx264', tier: QualityTier::p720()));

        $stream = self::probe($this->join('h264'), ['-count_frames', '-show_streams'])['streams'][0];
        self::assertSame(['50/1', '50', 640, 360], [$stream['r_frame_rate'], $stream['nb_read_frames'], $stream['width'], $stream['height']]);
    }

    public function testAnAnamorphicDvdFrameComesOutWithSquarePixelsAtItsDisplayAspect(): void
    {
        $source = $this->work . '/anamorphic.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=720x480:r=30000/1001:d=1', '-vf', 'setsar=32/27',
            '-c:v', 'mpeg2video', '-q:v', '4', $source,
        ]);
        $this->encode($this->video($source, 'libx264', tier: QualityTier::p1080()));

        $stream = self::probe($this->join('h264'))['streams'][0];
        self::assertSame([854, 480, '1:1'], [$stream['width'], $stream['height'], $stream['sample_aspect_ratio']]);
    }

    /** @param array{int, int} $frame */
    #[DataProvider('turns')]
    public function testAPhonesTurnedPictureKeepsItsShape(int $degrees, ?QualityTier $tier, array $frame): void
    {
        $level = $this->work . '/level.mp4';
        $source = $this->work . '/turned.mp4';
        self::ffmpeg(['-f', 'lavfi', '-i', 'testsrc2=s=1280x720:r=25:d=1', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $level]);
        self::ffmpeg(['-display_rotation', (string) $degrees, '-i', $level, '-c', 'copy', $source]);
        $video = $this->video($source, 'libx264', tier: $tier);
        self::assertSame($degrees === 180 ? [1280, 720] : [720, 1280], [$video->probe->width, $video->probe->height]);
        $this->encode($video);

        $output = $this->join('h264');

        $stream = self::probe($output)['streams'][0];
        self::assertSame([...$frame, '1:1'], [$stream['width'], $stream['height'], $stream['sample_aspect_ratio']]);
        self::assertArrayNotHasKey('side_data_list', $stream, 'The file\'s picture is turned already.');
        $upright = sprintf('scale=%d:%d:flags=lanczos,setsar=1,settb=1/25,setpts=N', ...$frame);
        $compared = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-nostdin', '-v', 'info', '-i', $output, '-noautorotate', '-i', $source,
            '-lavfi', sprintf('[0:v]settb=1/25,setpts=N[a];[1:v]%s,%s[b];[a][b]psnr', self::TURNS[$degrees], $upright), '-f', 'null', '-',
        ], 300);
        self::assertSame(1, preg_match('/ min:([0-9.]+) /', $compared['error'], $psnr), $compared['error']);
        self::assertGreaterThan(28.0, (float) $psnr[1]);
    }

    /** @return iterable<string, array{int, ?QualityTier, array{int, int}}> */
    public static function turns(): iterable
    {
        yield '90 degrees, the source\'s frame' => [90, null, [720, 1280]];
        yield '90 degrees, 480p' => [90, QualityTier::p480(), [480, 854]];
        yield '180 degrees, the source\'s frame' => [180, null, [1280, 720]];
        yield '180 degrees, 480p' => [180, QualityTier::p480(), [854, 480]];
        yield '270 degrees, the source\'s frame' => [270, null, [720, 1280]];
        yield '270 degrees, 480p' => [270, QualityTier::p480(), [480, 854]];
    }

    private function join(string $codec): string
    {
        $output = $this->work . '/download.mp4';
        $manifest = ChunkManifest::load($this->work);
        self::assertNotNull($manifest);
        new OfflineMuxer()->join($manifest, $codec, [], [], [], [], null, $output);

        return $output;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\ToneMapMethod;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\VideoFilterBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the software part of each hardware tone map, the filters between its download and its upload, on
 * a generated 10-bit HDR picture and compares the picture it hands the upload with the software encode's
 * tone-mapped picture, both repacked as NV12. Ending in NV12 directly leaves the conversion of the
 * tone-mapped RGB picture to an auto-inserted swscale, which clips it where zscale does not.
 */
final class VideoFilterBuilderToneMapMediaTest extends TestCase
{
    /** @return iterable<string, array{HardwareAccelerator, string}> */
    public static function chains(): iterable
    {
        foreach ([HardwareAccelerator::Nvenc, HardwareAccelerator::Vaapi, HardwareAccelerator::Qsv, HardwareAccelerator::Amf] as $accelerator) {
            yield $accelerator->value . ' PQ' => [$accelerator, 'smpte2084'];
            yield $accelerator->value . ' HLG' => [$accelerator, 'arib-std-b67'];
        }
    }

    #[DataProvider('chains')]
    public function testAHardwareToneMapUploadsTheSoftwareToneMapsPicture(HardwareAccelerator $accelerator, string $transfer): void
    {
        $probe = VideoProbeResult::fromProbeOutput(['streams' => [[
            'codec_type' => 'video', 'width' => 256, 'height' => 144, 'pix_fmt' => 'yuv420p10le',
            'color_primaries' => 'bt2020', 'color_transfer' => $transfer, 'color_space' => 'bt2020nc',
        ]]]);
        $toneMap = static fn (HardwareAccelerator $accelerator): string => VideoFilterBuilder::create($accelerator)
            ->tonemap($probe, ToneMapMethod::Hable, ColorSpace::bt709(), deletesHdrMetadata: true)
            ->build();
        $hardware = $toneMap($accelerator);
        self::assertStringStartsWith('hwdownload,', $hardware);

        self::assertSame(
            self::pictureHash($toneMap(HardwareAccelerator::None), $transfer),
            self::pictureHash(str_replace(['hwdownload,', ',hwupload_cuda', ',hwupload'], '', $hardware), $transfer),
        );
    }

    /** @return iterable<string, array{string, string}> a transfer, and the colours a stream leaves out */
    public static function missingColours(): iterable
    {
        yield 'PQ named by the container only' => ['smpte2084', 'color_primaries=unknown:color_trc=unknown:colorspace=unknown'];
        yield 'HLG named by the container only' => ['arib-std-b67', 'color_primaries=unknown:color_trc=unknown:colorspace=unknown'];
        yield 'a stream that names no matrix' => ['smpte2084', 'colorspace=unknown'];
        yield 'a stream that names no primaries' => ['smpte2084', 'color_primaries=unknown'];
    }

    #[DataProvider('missingColours')]
    public function testAnHdrPictureWhoseFramesLackColoursIsMappedLikeOneThatNamesThem(string $transfer, string $missing): void
    {
        $stream = ['codec_type' => 'video', 'width' => 256, 'height' => 144, 'pix_fmt' => 'yuv420p10le', 'color_transfer' => $transfer];
        $toneMap = VideoFilterBuilder::create()
            ->tonemap(VideoProbeResult::fromProbeOutput(['streams' => [$stream]]), ToneMapMethod::Hable, ColorSpace::bt709())
            ->build();

        self::assertSame(self::pictureHash($toneMap, $transfer), self::pictureHash('setparams=' . $missing . ',' . $toneMap, $transfer));
    }

    /** The MD5 of every frame of one second of testsrc2, tagged as a 10-bit BT.2020 picture, filtered and repacked as NV12. */
    private static function pictureHash(string $filters, string $transfer): string
    {
        $process = new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'testsrc2=s=256x144:r=24:d=1',
            '-vf', sprintf('format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=%s:colorspace=bt2020nc:range=tv,%s,format=nv12', $transfer, $filters),
            '-f', 'md5', '-']);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());

        return $process->getOutput();
    }
}

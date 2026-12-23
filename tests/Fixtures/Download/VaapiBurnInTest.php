<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Download;

use App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download\DrawnSubtitles;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whole downloads with a subtitle drawn into the picture, on the VAAPI encoders downloads use: the
 * subtitle is drawn in software and the finished picture uploaded, for a script in the filter chain and
 * for an image stream in a filter graph of two inputs. No suite holds it, because the backend runner fails on a
 * skipped test and its containers get no GPU. It runs by hand in the worker image, with the render node
 * and the group that owns it:
 *
 *     docker run --rm --device /dev/dri/renderD128 --group-add "$(stat -c %g /dev/dri/renderD128)" \
 *       -v "$PWD:/app:ro" -w /app --entrypoint php IMAGE \
 *       vendor/bin/phpunit --cache-directory /tmp/phpunit tests/Fixtures/Download/VaapiBurnInTest.php
 *
 * A case skips where the render node is absent or this user cannot open it, and where its driver has no
 * such encoder.
 */
final class VaapiBurnInTest extends TestCase
{
    use DrawnSubtitles;

    private const string RENDER_NODE = '/dev/dri/renderD128';

    /** @return iterable<string, array{string, string, int, string, float}> the encoder, its codec, the bit depth, the subtitle and the luma of the drawn subtitle as a share of the signal range */
    public static function drawings(): iterable
    {
        foreach (['h264_vaapi' => 'h264', 'av1_vaapi' => 'av1'] as $encoder => $codec) {
            yield $encoder . ', a script' => [$encoder, $codec, 8, 'ass', 0.886];
            yield $encoder . ', an image stream' => [$encoder, $codec, 8, 'hdmv_pgs_subtitle', 1.0];
        }
        yield 'av1_vaapi, an image stream in PQ' => ['av1_vaapi', 'av1', 10, 'hdmv_pgs_subtitle', 0.5807];
    }

    #[DataProvider('drawings')]
    public function testASubtitleIsDrawnWhenAndWhereTheSourceShowsIt(string $encoder, string $codec, int $bitDepth, string $key, float $luma): void
    {
        self::requireEncoder($encoder, $bitDepth);
        [$video, $source] = $this->source($bitDepth === 10
            ? ['color=c=0x202020:s=640x360:r=24:d=8', '-vf', 'format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv', '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error']
            : ['color=c=0x202020:s=640x360:r=24:d=8', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-bsf:v', 'h264_metadata=colour_primaries=1:transfer_characteristics=1:matrix_coefficients=1:video_full_range_flag=0']);
        $qualified = new QualifiedDownloadEncoders(str_repeat('d', 32), [new DownloadEncoder($encoder, $codec, HardwareAccelerator::Vaapi, self::RENDER_NODE, [$bitDepth => ['quality' => 'cqp']], 'radeonsi')], []);

        $output = $this->draw($video, $source, $key, ['videoCodec' => $codec, 'keepHdr' => $bitDepth === 10], $qualified);

        $stream = self::probe($output)['streams'][0];
        self::assertSame([$codec, 640, 360, $bitDepth === 10 ? 'yuv420p10le' : 'yuv420p'], [$stream['codec_name'], $stream['width'], $stream['height'], $stream['pix_fmt']]);
        $this->assertStairs($output, $luma, glyph: $key === 'ass');
    }

    private static function requireEncoder(string $encoder, int $bitDepth): void
    {
        if (!is_readable(self::RENDER_NODE) || !is_writable(self::RENDER_NODE)) {
            self::markTestSkipped(self::RENDER_NODE . ' is absent or this user cannot open it.');
        }
        $encode = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-init_hw_device', 'vaapi=va:' . self::RENDER_NODE, '-filter_hw_device', 'va',
            '-f', 'lavfi', '-i', 'testsrc2=s=640x360:r=24:d=1', '-vf', sprintf('format=%s,hwupload', $bitDepth === 10 ? 'p010' : 'nv12'),
            '-c:v', $encoder, '-f', 'null', '-'], 60);
        if ($encode['code'] !== 0) {
            $error = trim($encode['error']);
            self::markTestSkipped(sprintf('%s has no %s at %d bits: %s', self::RENDER_NODE, $encoder, $bitDepth, $error));
        }
    }
}

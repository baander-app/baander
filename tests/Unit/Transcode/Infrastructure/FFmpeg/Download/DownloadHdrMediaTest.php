<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use PHPUnit\Framework\TestCase;

/**
 * Downloads generated HDR10 and HLG sources, whose HEVC streams carry mastering display and content
 * light metadata in their SEI messages, with HDR kept and with HDR off.
 */
final class DownloadHdrMediaTest extends TestCase
{
    use DownloadMedia;

    private const string MASTERING_DISPLAY = 'G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1)';

    public function testAnHdr10SourceDownloadedAt1080pWithHdrKeptIsMain10WithItsColourAndMasteringBoxes(): void
    {
        $output = $this->download($this->source(3840, 2160, 'smpte2084'), bitDepth: 10, hdr: true, tier: QualityTier::p1080());

        $stream = self::probe($output)['streams'][0];
        self::assertSame(
            ['hevc', 'Main 10', 'yuv420p10le', 1920, 1080, 'bt2020', 'smpte2084', 'bt2020nc'],
            [$stream['codec_name'], $stream['profile'], $stream['pix_fmt'], $stream['width'], $stream['height'], $stream['color_primaries'], $stream['color_transfer'], $stream['color_space']],
        );
        $sideData = array_column($stream['side_data_list'] ?? [], 'side_data_type');
        self::assertContains('Mastering display metadata', $sideData);
        self::assertContains('Content light level metadata', $sideData);
        $index = self::index($output);
        foreach (['colr', 'mdcv', 'clli'] as $box) {
            self::assertStringContainsString($box, $index, sprintf('The sample entry carries a %s box.', $box));
        }
    }

    public function testAnHlgSourceKeepsHlg(): void
    {
        $output = $this->download($this->source(640, 360, 'arib-std-b67'), bitDepth: 10, hdr: true);

        $stream = self::probe($output)['streams'][0];
        self::assertSame(['yuv420p10le', 'bt2020', 'arib-std-b67'], [$stream['pix_fmt'], $stream['color_primaries'], $stream['color_transfer']]);
    }

    public function testTheHdr10SourceWithHdrOffIsToneMappedTo8BitBt709(): void
    {
        $output = $this->download($this->source(3840, 2160, 'smpte2084'), bitDepth: 8, hdr: false, tier: QualityTier::p1080());

        $stream = self::probe($output)['streams'][0];
        self::assertSame(
            ['Main', 'yuv420p', 1920, 1080, 'bt709', 'bt709', 'bt709'],
            [$stream['profile'], $stream['pix_fmt'], $stream['width'], $stream['height'], $stream['color_primaries'], $stream['color_transfer'], $stream['color_space']],
        );
        self::assertSame([], array_column($stream['side_data_list'] ?? [], 'side_data_type'));
    }

    public function testAnHdrSourceWhoseColoursOnlyItsContainerNamesKeepsThemOrIsToneMapped(): void
    {
        $source = self::withoutStreamColours($this->source(640, 360, 'smpte2084'), $this->work . '/container.mp4');

        $hdr = self::probe($this->download($source, bitDepth: 10, hdr: true))['streams'][0];
        self::assertSame(['bt2020', 'smpte2084', 'bt2020nc'], [$hdr['color_primaries'] ?? null, $hdr['color_transfer'] ?? null, $hdr['color_space'] ?? null]);

        $sdr = self::probe($this->download($source, bitDepth: 8, hdr: false))['streams'][0];
        self::assertSame(['bt709', 'bt709', 'bt709'], [$sdr['color_primaries'], $sdr['color_transfer'], $sdr['color_space']]);
    }

    private function download(string $source, int $bitDepth, bool $hdr, ?QualityTier $tier = null): string
    {
        $video = $this->video($source, 'libx265', $bitDepth, $hdr, $tier);
        $manifest = $this->encode($video);
        $output = $this->work . '/download.mp4';
        new OfflineMuxer()->join($manifest, 'hevc', [], [], [], [], null, $output);

        return $output;
    }

    /** One second of 10-bit HEVC at BT.2020 with the transfer, its frames carrying HDR10 metadata. */
    private function source(int $width, int $height, string $transfer): string
    {
        $path = sprintf('%s/source-%s.mp4', $this->work, $transfer);
        self::ffmpeg([
            '-f', 'lavfi', '-i', sprintf('testsrc2=s=%dx%d:r=24:d=1', $width, $height),
            '-vf', sprintf('setparams=color_primaries=bt2020:color_trc=%s:colorspace=bt2020nc:range=tv', $transfer),
            '-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast',
            '-x265-params', sprintf('log-level=error:hdr10=1:master-display=%s:max-cll=1000,400', self::MASTERING_DISPLAY),
            '-tag:v', 'hvc1', $path,
        ]);

        return $path;
    }

    /** The file's index, which holds the sample entry's boxes. */
    private static function index(string $path): string
    {
        $file = (string) file_get_contents($path, length: 1 << 20);
        $moov = strpos($file, 'moov');
        self::assertIsInt($moov);

        return substr($file, $moov - 4, unpack('N', substr($file, $moov - 4, 4))[1]);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\VmafModel;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** The download chunk's command when libplacebo filters its picture on a Vulkan device. */
final class LibplaceboChainTest extends TestCase
{
    private const string OUTPUT = '/srv/baander/downloads/work/chunk-00001.mp4.part';

    /** The chunk ends just before the next one starts, and its first frame shows at zero. */
    private const string TIMING = 'trim=end=120.118000,setpts=if(N\\,PTS\\,0)';

    private const string SDR = 'colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv';

    private const string PQ = 'colorspace=bt2020nc:color_primaries=bt2020:color_trc=smpte2084:range=tv';

    private const string HDR_METADATA_DELETION = 'sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA,sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL';

    public function testAProfile5SourceKeptHdrIsReshapedToPqOnLavapipeAndEncodedInSoftware(): void
    {
        $command = self::chunk(self::video(self::profile5(1920, 1080), self::software('libx265', 'hevc'), 10, true, self::lavapipe()));

        self::assertSame(['-init_hw_device', 'vulkan=pl:llvmpipe', '-filter_hw_device', 'pl'], self::deviceOptions($command));
        self::assertSame(
            'libplacebo=' . self::PQ . ':format=yuv420p10le:apply_dolbyvision=1:peak_detect=0,' . self::TIMING,
            self::filters($command),
        );
    }

    public function testAProfile5SourceDownloadedAt1080pInSdrIsReshapedScaledAndToneMappedInOnePass(): void
    {
        $command = self::chunk(self::video(self::profile5(3840, 2160), self::software('libx264', 'h264'), 8, false, self::lavapipe(), QualityTier::p1080()));

        self::assertSame(
            'libplacebo=w=1920:h=1080:downscaler=lanczos:upscaler=lanczos:' . self::SDR . ':format=yuv420p:apply_dolbyvision=1:peak_detect=0,'
                . 'setsar=1,' . self::HDR_METADATA_DELETION . ',' . self::TIMING,
            self::filters($command),
        );
        self::assertStringNotContainsString('zscale', self::filters($command), 'The software tone map does not run as well.');
    }

    public function testOnAGpuTheVulkanDeviceIsDerivedFromTheVaapiDeviceAndItsOutputUploadedToAVaapiEncoder(): void
    {
        $encoder = new DownloadEncoder('h264_vaapi', 'h264', HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [8 => ['quality' => 'icq']]);
        $command = self::chunk(self::video(self::profile5(1920, 1080), $encoder, 8, false, self::radv()));

        self::assertSame(
            ['-init_hw_device', 'vaapi=va:/dev/dri/renderD128', '-init_hw_device', 'vulkan=pl@va', '-filter_hw_device', 'pl'],
            self::deviceOptions($command),
        );
        self::assertCount(1, array_keys($command, '-filter_hw_device', true), 'Each command names one filter device.');
        self::assertSame(
            'libplacebo=' . self::SDR . ':format=nv12:apply_dolbyvision=1:peak_detect=0,' . self::HDR_METADATA_DELETION . ',hwupload=derive_device=vaapi,' . self::TIMING,
            self::filters($command),
        );
    }

    public function testAProfile8BaseLayerToneMappedByLibplaceboIgnoresItsRpu(): void
    {
        $command = self::chunk(self::video(self::probe(1920, 1080, ColorSpace::bt2020Pq()), self::software('libx264', 'h264'), 8, false, self::radv(), picture: new SourcePicture(doviProfile: 8)));

        self::assertStringContainsString(':apply_dolbyvision=0:', self::filters($command));
    }

    public function testTheDeviceDriverIsPartOfTheParameterHash(): void
    {
        $builder = new DownloadCommandBuilder();
        $hdr = self::probe(1920, 1080, ColorSpace::bt2020Pq());
        $hash = static fn (?LibplaceboDevice $device): string => $builder->parameterHash(self::video($hdr, self::software('libx265', 'hevc'), 8, false, $device, picture: new SourcePicture()));

        self::assertNotSame($hash(null), $hash(self::radv()), 'The software chain and libplacebo make different pictures.');
        self::assertNotSame($hash(self::lavapipe()), $hash(self::radv()), 'Another device makes another picture.');
        self::assertSame($hash(self::lavapipe()), $hash(new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 20.1.0, 256 bits)', '', ['libx265' => [8]])));
    }

    public function testADownloadVideoRefusesAPictureItsDeviceCannotConvert(): void
    {
        $vaapi = new DownloadEncoder('hevc_vaapi', 'hevc', HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [10 => ['quality' => 'icq']]);
        $refusals = [
            'profile 5 without a libplacebo device' => static fn () => self::video(self::profile5(1920, 1080), self::software('libx265', 'hevc'), 10, true, null),
            'profile 5 above 1080p on lavapipe' => static fn () => self::video(self::profile5(3840, 2160), self::software('libx265', 'hevc'), 10, true, self::lavapipe()),
            'a VAAPI encoder fed from lavapipe' => static fn () => self::video(self::profile5(1920, 1080), $vaapi, 10, true, self::lavapipe()),
            'a VAAPI encoder on another node than the Vulkan device' => static fn () => self::video(
                self::profile5(1920, 1080),
                new DownloadEncoder('hevc_vaapi', 'hevc', HardwareAccelerator::Vaapi, '/dev/dri/renderD129', [10 => ['quality' => 'icq']]),
                10,
                true,
                self::radv(),
            ),
            'libplacebo on an SDR source' => static fn () => self::video(self::probe(1920, 1080, ColorSpace::bt709()), self::software('libx264', 'h264'), 8, false, self::lavapipe(), picture: new SourcePicture()),
            'libplacebo on an HDR10 source that keeps HDR' => static fn () => self::video(self::probe(1920, 1080, ColorSpace::bt2020Pq()), self::software('libx265', 'hevc'), 10, true, self::lavapipe(), picture: new SourcePicture()),
        ];
        foreach ($refusals as $case => $refusal) {
            try {
                $refusal();
                self::fail('A download video accepted ' . $case);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertTrue(self::video(self::profile5(3840, 2160), self::software('libx265', 'hevc'), 10, true, self::radv())->hdrSource(), 'A GPU converts any frame.');
    }

    public function testAnHdrSampleIsScoredOnCopiesThatLoseTheirHdrMetadataAndAreToneMappedOnTheScoringDevice(): void
    {
        $video = self::video(self::probe(3840, 2160, ColorSpace::bt2020Pq()), self::software('libx265', 'hevc'), 10, true, null, picture: new SourcePicture());
        $command = self::scoring($video, self::lavapipe());
        $toSdr = 'sidedata=mode=delete:type=DYNAMIC_HDR_PLUS,sidedata=mode=delete:type=DOVI_METADATA,'
            . 'sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA,sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL,'
            . 'libplacebo=colorspace=bt709:color_primaries=bt709:color_trc=bt709:range=tv:format=yuv420p:apply_dolbyvision=0:peak_detect=0';

        self::assertSame(['-init_hw_device', 'vulkan=pl:llvmpipe', '-filter_hw_device', 'pl'], array_slice($command, 7, 4));
        self::assertStringStartsWith('[1:v:0]scale=1920:1080:flags=bicubic,' . $toSdr . ',settb=1/25', self::graph($command));
        self::assertStringContainsString('trim=end_frame=480,scale=1920:1080:flags=bicubic,' . $toSdr . ',settb=1/25', self::graph($command));
        self::assertStringNotContainsString('zscale', self::graph($command));
        self::assertStringContainsString('zscale', self::graph(self::scoring($video, null)), 'Without a scoring device the software chain tone-maps both copies.');
    }

    public function testAProfile5ReferenceIsReshapedAsTheEncodeReshapesItBeforeItsScoringToneMap(): void
    {
        $graph = self::graph(self::scoring(self::video(self::profile5(1920, 1080), self::software('libx265', 'hevc'), 10, true, self::lavapipe()), self::lavapipe()));

        self::assertMatchesRegularExpression('/\[0:V:0\]trim=end_frame=480,scale=1920:1080:flags=bicubic,libplacebo=colorspace=bt2020nc:[^,]*:apply_dolbyvision=1:peak_detect=0,sidedata=mode=delete:type=DYNAMIC_HDR_PLUS/', $graph);
        self::assertStringStartsWith('[1:v:0]scale=1920:1080:flags=bicubic,sidedata=mode=delete:type=DYNAMIC_HDR_PLUS', $graph);
    }

    public function testAnSdrSampleOfAProfile5SourceIsScoredAgainstTheSourceThroughTheEncodesOwnLibplaceboFilter(): void
    {
        $command = self::scoring(self::video(self::profile5(1920, 1080), self::software('libx264', 'h264'), 8, false, self::lavapipe()), null);

        self::assertSame('vulkan=pl:llvmpipe', $command[8]);
        self::assertStringContainsString(
            '[0:V:0]trim=end_frame=480,libplacebo=' . self::SDR . ':format=yuv420p:apply_dolbyvision=1:peak_detect=0,scale=1920:1080:flags=bicubic,settb=1/25',
            self::graph($command),
        );
        self::assertStringStartsWith('[1:v:0]scale=1920:1080:flags=bicubic,settb=1/25', self::graph($command));

        $shrunk = self::scoring(self::video(self::profile5(3840, 2160), self::software('libx264', 'h264'), 8, false, self::lavapipe(), QualityTier::fromString('720p')), null);
        self::assertStringContainsString(
            '[0:V:0]trim=end_frame=480,libplacebo=w=1920:h=1080:downscaler=catmull_rom:upscaler=catmull_rom:' . self::SDR . ':format=yuv420p',
            self::graph($shrunk),
            'libplacebo scales the source too when it scaled the sample.',
        );
    }

    /** @return non-empty-list<string> */
    private static function scoring(DownloadVideo $video, ?LibplaceboDevice $scoring): array
    {
        return new VmafScorer('/usr/local/bin/ffmpeg')->command($video, new Chunk(0, 0, 480, 20_000_000), '/var/lib/baander/downloads/sample-00.mp4', VmafModel::Desktop, $scoring);
    }

    /** @param list<string> $command */
    private static function graph(array $command): string
    {
        return $command[(int) array_search('-filter_complex', $command, true) + 1];
    }

    /** @return non-empty-list<string> */
    private static function chunk(DownloadVideo $video): array
    {
        return new DownloadCommandBuilder('/usr/local/bin/ffmpeg')->chunk($video, new Chunk(1, 120_120_000, 2880, 120_120_000), ChunkRate::quality(24.0), self::OUTPUT, 1);
    }

    /**
     * @param list<string> $command
     * @return list<string> the options between the filter thread count and the decoder's
     */
    private static function deviceOptions(array $command): array
    {
        $start = (int) array_search('-filter_threads', $command, true) + 2;

        return array_slice($command, $start, (int) array_search('-threads', $command, true) - $start);
    }

    /** @param list<string> $command */
    private static function filters(array $command): string
    {
        return $command[(int) array_search('-vf', $command, true) + 1];
    }

    private static function video(
        VideoProbeResult $probe,
        DownloadEncoder $encoder,
        int $bitDepth,
        bool $hdr,
        ?LibplaceboDevice $device,
        ?QualityTier $tier = null,
        SourcePicture $picture = new SourcePicture(doviProfile: 5),
    ): DownloadVideo {
        return new DownloadVideo(VideoSourceInput::file('/media/movies/Heat.mp4'), $probe, $picture, $encoder, $bitDepth, $hdr, $tier, libplacebo: $device);
    }

    private static function software(string $encoder, string $codec): DownloadEncoder
    {
        $modes = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

        return new DownloadEncoder($encoder, $codec, HardwareAccelerator::None, '', $codec === 'h264' ? [8 => $modes] : [8 => $modes, 10 => $modes]);
    }

    private static function lavapipe(): LibplaceboDevice
    {
        return new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8], 'libx265' => [8, 10]]);
    }

    private static function radv(): LibplaceboDevice
    {
        return new LibplaceboDevice('radv', 'AMD Radeon Graphics (RADV GFX1201)', '/dev/dri/renderD128', ['libx264' => [8], 'libx265' => [8, 10], 'h264_vaapi' => [8]]);
    }

    /** A profile 5 stream states no colour: its picture is IPT until the RPU reshapes it. */
    private static function profile5(int $width, int $height): VideoProbeResult
    {
        return self::probe($width, $height, null);
    }

    private static function probe(int $width, int $height, ?ColorSpace $colorSpace): VideoProbeResult
    {
        return new VideoProbeResult(
            duration: 7200.0,
            width: $width,
            height: $height,
            framerate: 23.976,
            colorSpace: $colorSpace,
            colorRange: 'tv',
            pixFmt: 'yuv420p10le',
            videoBitrate: 0,
            videoCodec: 'hevc',
            audioChannels: 2,
            audioCodec: 'aac',
            audioSampleRate: 48_000,
            isInterlaced: false,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DownloadCommandBuilderTest extends TestCase
{
    private const string OUTPUT = '/srv/baander/downloads/work/chunk-00001.mp4.part';

    /** The chunk ends just before the next one starts, and its first frame shows at zero. */
    private const string TIMING = 'trim=end=120.118000,setpts=if(N\\,PTS\\,0)';

    private const array SOURCE = [
        '-threads', '1', '-ss', '120.120000', '-format_whitelist', 'mov,matroska,avi,asf', '-protocol_whitelist', 'file',
        '-i', '/media/movies/Heat.mkv', '-map', '0:V:0',
    ];

    private const array OPENING = ['/usr/local/bin/ffmpeg', '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y', '-filter_threads', '1'];

    private const array CLOSING = ['-map_metadata', '-1', '-map_chapters', '-1', '-f', 'mp4', self::OUTPUT];

    public function testAnHdr10SourceKeepsHdrInMain10AtItsPinnedLevel(): void
    {
        $video = self::video(self::probe(3840, 2160, ColorSpace::bt2020Pq()), self::encoder('libx265', 'hevc'), 10, true, QualityTier::p1080());

        self::assertSame([
            ...self::OPENING, ...self::SOURCE,
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc,scale=1920:1080:flags=lanczos,setsar=1,format=yuv420p10le,' . self::TIMING,
            '-frames:v', '2880',
            '-c:v', 'libx265', '-profile:v', 'main10', '-tag:v', 'hvc1',
            '-x265-params', 'log-level=error:info=0:open-gop=0:level-idc=4.0:high-tier=0:pools=1', '-dolbyvision', '0',
            '-crf', '24',
            ...self::CLOSING,
        ], self::chunk($video, ChunkRate::quality(24.0)));
    }

    public function testATurnedAnamorphicPictureFitsTheTierAsItShows(): void
    {
        $probe = self::probe(1440, 1080, ColorSpace::bt709());

        self::assertSame([1080, 1440], DownloadVideo::frameOf($probe, new SourcePicture(3, 4, quarterTurn: true), null));
        self::assertSame([720, 1280], DownloadVideo::frameOf($probe, new SourcePicture(3, 4, quarterTurn: true), QualityTier::p720()));
        self::assertSame([1280, 720], DownloadVideo::frameOf($probe, new SourcePicture(4, 3), QualityTier::p720()));
    }

    public function testAnHdrSourceWithHdrOffIsToneMappedAfterScalingAndLosesItsHdrMetadata(): void
    {
        $video = self::video(self::probe(3840, 2160, ColorSpace::bt2020Pq()), self::encoder('libx264', 'h264'), 8, false, QualityTier::p1080(), 30_000_000);

        self::assertSame([
            ...self::OPENING, ...self::SOURCE,
            '-vf', 'scale=1920:1080:flags=lanczos,setsar=1,'
                . 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc,zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p,'
                . 'sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA,sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL,'
                . 'format=yuv420p,' . self::TIMING,
            '-frames:v', '2880',
            '-c:v', 'libx264', '-profile:v', 'high', '-level:v', '4.1', '-threads', '1',
            '-b:v', '20000000', '-maxrate', '30000000', '-bufsize', '40000000',
            ...self::CLOSING,
        ], self::chunk($video, ChunkRate::average(DownloadRateMode::Bitrate, 20_000_000)));
    }

    public function testAnInterlacedAnamorphicSourceIsDeinterlacedAndScaledToSquarePixelsBeforeAVaapiUpload(): void
    {
        $encoder = new DownloadEncoder('av1_vaapi', 'av1', HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [8 => ['quality' => 'qvbr']]);
        $video = self::video(self::probe(720, 576, ColorSpace::bt709(), interlaced: true, frameRate: 25.0), $encoder, 8, false, QualityTier::p1080(), 6_000_000, new SourcePicture(16, 15));

        self::assertSame([
            ...self::OPENING,
            '-init_hw_device', 'vaapi=va:/dev/dri/renderD128', '-filter_hw_device', 'va',
            ...self::SOURCE,
            '-vf', 'bwdif=mode=send_frame,scale=768:576:flags=lanczos,setsar=1,format=nv12,hwupload,' . self::TIMING,
            '-frames:v', '2880',
            '-c:v', 'av1_vaapi', '-tier', 'main', '-level', '4',
            '-rc_mode', 'QVBR', '-global_quality', '30', '-b:v', '4000000', '-maxrate', '6000000', '-bufsize', '8000000',
            ...self::CLOSING,
        ], self::chunk($video, ChunkRate::quality(30.0, 4_000_000)));
    }

    public function testEachEncoderPinsItsLevelAndClosesItsGops(): void
    {
        $probe = self::probe(1920, 1080, ColorSpace::bt709());
        $options = static function (string $encoder, string $codec, string $control, HardwareAccelerator $accelerator = HardwareAccelerator::None) use ($probe): array {
            $video = self::video($probe, new DownloadEncoder($encoder, $codec, $accelerator, '/dev/dri/renderD128', [8 => ['quality' => $control]]), 8, false);
            $command = self::chunk($video, ChunkRate::quality(30.0));
            $start = (int) array_search('-c:v', $command, true);

            return array_slice($command, $start, (int) array_search('-map_metadata', $command, true) - $start);
        };

        self::assertSame(['-c:v', 'libsvtav1', '-svtav1-params', 'level=40:undershoot-pct=0:overshoot-pct=5:lp=1', '-dolbyvision', '0', '-crf', '30'], $options('libsvtav1', 'av1', 'crf'), 'SVT-AV1 names seq_level_idx 8 as level 4.0.');
        self::assertSame(
            ['-c:v', 'libvvenc', '-pix_fmt', 'yuv420p10le', '-preset', 'faster', '-vvenc-params', 'POC0IDR=1:DecodingRefreshType=idr_no_radl:IntraPeriod=30:HrdParametersPresent=0:IFP=0', '-threads', '1', '-tag:v', 'vvc1', '-qp', '30'],
            $options('libvvenc', 'vvc', 'qp'),
        );
        self::assertSame(
            ['-c:v', 'h264_vaapi', '-profile:v', 'high', '-level', '40', '-idr_interval', '0', '-rc_mode', 'ICQ', '-global_quality', '30'],
            $options('h264_vaapi', 'h264', 'icq', HardwareAccelerator::Vaapi),
        );
        self::assertSame(
            ['-c:v', 'hevc_vaapi', '-profile:v', 'main', '-tier', 'main', '-level', '120', '-idr_interval', '0', '-tag:v', 'hvc1', '-rc_mode', 'ICQ', '-global_quality', '30'],
            $options('hevc_vaapi', 'hevc', 'icq', HardwareAccelerator::Vaapi),
        );
    }

    public function testTheThreadCountBoundsTheDecoderTheFilterGraphAndEachSoftwareEncodersPool(): void
    {
        $probe = self::probe(1920, 1080, ColorSpace::bt709());
        $chunk = static fn (DownloadEncoder $encoder): array => self::chunk(self::video($probe, $encoder, 8, false), ChunkRate::quality(30.0), threads: 3);
        $value = static function (array $command, string $option): string {
            $position = array_search($option, $command, true);

            return $position === false ? self::fail($option . ' is missing.') : $command[$position + 1];
        };

        self::assertSame([
            '/usr/local/bin/ffmpeg', '-nostdin', '-hide_banner', '-nostats', '-loglevel', 'error', '-y', '-filter_threads', '3',
            '-threads', '3', ...array_slice(self::SOURCE, 2),
            '-vf', 'format=yuv420p,' . self::TIMING,
            '-frames:v', '2880',
            '-c:v', 'libx264', '-profile:v', 'high', '-level:v', '4.0', '-threads', '3',
            '-crf', '30',
            ...self::CLOSING,
        ], $chunk(self::encoder('libx264', 'h264')));
        self::assertStringEndsWith(':pools=3', $value($chunk(self::encoder('libx265', 'hevc')), '-x265-params'));
        foreach ([1 => 1, 3 => 2, 6 => 3, 8 => 4, 32 => 4] as $threads => $level) {
            $command = self::chunk(self::video($probe, self::encoder('libsvtav1', 'av1'), 8, false), ChunkRate::quality(30.0), threads: $threads);
            self::assertSame('level=40:undershoot-pct=0:overshoot-pct=5:lp=' . $level, $value($command, '-svtav1-params'), 'SVT-AV1 takes a level of parallelism, not a count.');
        }

        $vaapi = $chunk(new DownloadEncoder('h264_vaapi', 'h264', HardwareAccelerator::Vaapi, '/dev/dri/renderD128', [8 => ['quality' => 'icq']]));
        self::assertSame(['-filter_threads', '3'], array_slice($vaapi, 7, 2));
        self::assertSame(['-threads', '3', '-ss'], array_slice($vaapi, 13, 3), 'The decoder threads follow the VAAPI device.');
        self::assertCount(1, array_keys($vaapi, '-threads', true), 'A VAAPI encoder takes no thread count.');
    }

    public function testTheParameterHashFollowsTheEncodersOptionsAndPictureButNotTheRate(): void
    {
        $builder = new DownloadCommandBuilder();
        $probe = self::probe(3840, 2160, ColorSpace::bt2020Pq());
        $hash = static fn (int $bitDepth, bool $hdr, ?int $peak = null): string => $builder->parameterHash(self::video($probe, self::encoder('libx265', 'hevc'), $bitDepth, $hdr, QualityTier::p1080(), $peak));

        self::assertSame($hash(10, true), $hash(10, true));
        self::assertNotSame($hash(10, true), $hash(10, false), 'Tone mapping changes the picture.');
        self::assertNotSame($hash(10, true), $hash(10, true, 15_000_000), 'A higher declared peak pins a higher level.');
        self::assertNotSame($hash(10, false), $hash(8, false));
    }

    public function testADownloadVideoRefusesWhatNoDownloadMakes(): void
    {
        $hdr = self::probe(3840, 2160, ColorSpace::bt2020Pq());
        $refusals = [
            'an NVENC encoder' => static fn () => self::video($hdr, new DownloadEncoder('hevc_nvenc', 'hevc', HardwareAccelerator::Nvenc, '', [10 => ['quality' => 'cq']]), 10, false),
            'HDR in H.264' => static fn () => self::video($hdr, self::encoder('libx264', 'h264'), 8, true),
            'HDR from an SDR source' => static fn () => self::video(self::probe(1920, 1080, ColorSpace::bt709()), self::encoder('libx265', 'hevc'), 10, true),
            'a bit depth the encoder is not qualified for' => static fn () => self::video($hdr, self::encoder('libx264', 'h264'), 10, false),
            'Dolby Vision profile 5' => static fn () => self::video($hdr, self::encoder('libx265', 'hevc'), 10, true, picture: new SourcePicture(doviProfile: 5)),
        ];
        foreach ($refusals as $case => $refusal) {
            try {
                $refusal();
                self::fail('A download video accepted ' . $case);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /** @return non-empty-list<string> */
    private static function chunk(DownloadVideo $video, ChunkRate $rate, int $threads = 1): array
    {
        return new DownloadCommandBuilder('/usr/local/bin/ffmpeg')->chunk($video, new Chunk(1, 120_120_000, 2880, 120_120_000), $rate, self::OUTPUT, $threads);
    }

    private static function video(
        VideoProbeResult $probe,
        DownloadEncoder $encoder,
        int $bitDepth,
        bool $hdr,
        ?QualityTier $tier = null,
        ?int $peakBitrate = null,
        SourcePicture $picture = new SourcePicture(),
    ): DownloadVideo {
        return new DownloadVideo(VideoSourceInput::file('/media/movies/Heat.mkv'), $probe, $picture, $encoder, $bitDepth, $hdr, $tier, $peakBitrate);
    }

    private static function encoder(string $encoder, string $codec): DownloadEncoder
    {
        $modes = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

        return new DownloadEncoder($encoder, $codec, HardwareAccelerator::None, '', $codec === 'h264' ? [8 => $modes] : [8 => $modes, 10 => $modes]);
    }

    private static function probe(int $width, int $height, ColorSpace $colorSpace, bool $interlaced = false, float $frameRate = 23.976): VideoProbeResult
    {
        return new VideoProbeResult(
            duration: 7200.0,
            width: $width,
            height: $height,
            framerate: $frameRate,
            colorSpace: $colorSpace,
            colorRange: 'tv',
            pixFmt: $colorSpace->isHdr() ? 'yuv420p10le' : 'yuv420p',
            videoBitrate: 0,
            videoCodec: 'hevc',
            audioChannels: 2,
            audioCodec: 'aac',
            audioSampleRate: 48_000,
            isInterlaced: $interlaced,
        );
    }
}

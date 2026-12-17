<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Domain\Model\Video;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\LibplaceboChain;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineDownloadEncode;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SourcePicture;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\TestCase;

/**
 * Downloads the image's Dolby Vision known-answer clips: a profile 5 clip, which is its reference
 * picture in IPT-PQ-c2 with identity reshaping, and a profile 8.1 clip whose HDR10 base layer is
 * that picture. libplacebo runs on lavapipe.
 */
final class DownloadDolbyVisionMediaTest extends TestCase
{
    use DownloadMedia;

    private const string CLIPS = '/opt/baander/dolby-vision';

    /** The PSNR a correct reshape of the clip keeps against its reference. */
    private const float KNOWN_ANSWER_PSNR = 40.0;

    public function testTheLibraryProbeReadsEachClipsDolbyVisionProfileThoughProfile5ReadsAsSdr(): void
    {
        $profile5 = self::libraryProbe(self::CLIPS . '/profile5.mp4');

        self::assertSame(5, $profile5->dolbyVisionProfile);
        self::assertFalse($profile5->isHdr(), 'A profile 5 stream carries no PQ tag, so only its profile tells it is HDR.');
        self::assertSame(8, self::libraryProbe(self::CLIPS . '/profile8.1.mp4')->dolbyVisionProfile);
        self::assertNull(self::libraryProbe(self::CLIPS . '/reference.mkv')->dolbyVisionProfile);
    }

    public function testAProfile5DownloadKeepingHdrIsHdr10WhosePictureIsTheKnownAnswer(): void
    {
        $output = $this->download(self::CLIPS . '/profile5.mp4', 'hevc', keepHdr: true);

        $stream = self::probe($output)['streams'][0];
        self::assertSame(
            ['hevc', 'Main 10', 'bt2020', 'smpte2084', 'bt2020nc'],
            [$stream['codec_name'], $stream['profile'], $stream['color_primaries'], $stream['color_transfer'], $stream['color_space']],
        );
        self::assertNotContains('DOVI configuration record', array_column($stream['side_data_list'] ?? [], 'side_data_type'));
        self::assertGreaterThan(self::KNOWN_ANSWER_PSNR, self::lowestPsnr($output, 'format=yuv420p10le', self::CLIPS . '/reference.mkv', 'format=yuv420p10le'));
    }

    public function testAProfile5DownloadInSdrIsToneMappedToBt709WithoutHdrOrDolbyVisionMetadata(): void
    {
        $output = $this->download(self::CLIPS . '/profile5.mp4', 'h264', keepHdr: false);

        $stream = self::probe($output)['streams'][0];
        self::assertSame(['yuv420p', 'bt709', 'bt709'], [$stream['pix_fmt'], $stream['color_primaries'], $stream['color_transfer']]);
        self::assertSame([], array_column($stream['side_data_list'] ?? [], 'side_data_type'));
        self::assertSame([], self::frameSideData($output));
    }

    public function testWithoutALibplaceboDeviceAProfile5DownloadFailsAsEncoderUnavailable(): void
    {
        $this->assertFailure(OfflineEncodeError::EncoderUnavailable, fn () => $this->download(self::CLIPS . '/profile5.mp4', 'hevc', keepHdr: true, devices: []));
    }

    public function testOnLavapipeAProfile5PictureAbove1080pIsUnavailable(): void
    {
        $choose = static fn (?QualityTier $tier): array => OfflineDownloadEncode::encoderAndDevice(
            self::qualified([self::lavapipe()]), 'hevc', 10, DownloadRateMode::Quality, null, new SourcePicture(doviProfile: 5), self::sourceProbe(3840, 2160), true, $tier,
        );

        self::assertSame(['libx265', 'lavapipe'], [$choose(QualityTier::fromString('1080p'))[0]->encoder, $choose(QualityTier::fromString('1080p'))[1]?->driver]);
        $this->assertFailure(OfflineEncodeError::EncoderUnavailable, static fn (): array => $choose(null), 'up to 1920x1080');
        $this->assertFailure(OfflineEncodeError::EncoderUnavailable, static fn (): array => $choose(QualityTier::fromString('1440p')), 'up to 1920x1080');
    }

    public function testAProfile5ChunkWhoseRpuIsCorruptFailsAsEncodeFailedAndWritesNoChunk(): void
    {
        $corrupt = $this->corruptRpu(self::CLIPS . '/profile5.mp4', frame: 4);

        $this->assertFailure(OfflineEncodeError::EncodeFailed, fn () => $this->download($corrupt, 'hevc', keepHdr: true), 'Dolby Vision metadata');
        self::assertSame([], glob($this->work . '/encode/chunk-*') ?: [], 'No chunk is written.');
    }

    public function testAProfile81SourceEncodesItsBaseLayerOnLibplaceboAndOnTheSoftwareChainAlike(): void
    {
        $source = self::CLIPS . '/profile8.1.mp4';
        $softwareChain = DownloadCommandBuilder::toneMap($this->video($source, 'libx264')) ?? self::fail('The base layer is HDR10.');
        $placebo = $this->downloadVideo($source, 'libx264', self::lavapipe());

        self::assertGreaterThan(35.0, self::lowestPsnr($this->encodeVideo($placebo), 'format=yuv420p', $source, LibplaceboChain::filter(false, 'yuv420p', applyDolbyVision: false), self::lavapipe()));
        self::assertGreaterThan(35.0, self::lowestPsnr($this->encodeVideo($this->video($source, 'libx264')), 'format=yuv420p', $source, $softwareChain));
    }

    public function testAProfile81SourceKeptHdrEncodesWithoutAnRpu(): void
    {
        $output = $this->encodeVideo($this->video(self::CLIPS . '/profile8.1.mp4', 'libx265', 10, true));

        $stream = self::probe($output)['streams'][0];
        self::assertSame(['bt2020', 'smpte2084'], [$stream['color_primaries'], $stream['color_transfer']]);
        self::assertNotContains('DOVI configuration record', array_column($stream['side_data_list'] ?? [], 'side_data_type'));
        self::assertSame([], array_intersect(self::frameSideData($output), ['Dolby Vision RPU Data', 'Dolby Vision Metadata']));
    }

    /** @param list<LibplaceboDevice>|null $devices the worker's libplacebo devices, lavapipe when null */
    private function download(string $source, string $codec, bool $keepHdr, ?array $devices = null): string
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $video = Video::create($source, 'dolby-vision-clip');
        $videos->method('findByUuid')->willReturn($video);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            $video->getId(), $video->getPublicId()->toString(), $source, basename($source), (int) filesize($source), 'video/mp4',
            'dolby-vision-clip', 'mov,mp4,m4a,3gp,3g2,mj2', 'hevc', 0, [], 640, 360, 24.0, 8 / 24,
        ));
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn('ffmpeg');
        $encode = new OfflineDownloadEncode(
            $videos,
            $settings,
            new AacImplementationProbe('/usr/bin/ffmpeg'),
            new ChunkPlanner(),
            new DownloadCommandBuilder(),
            new OfflineMuxer(),
            new HdrSideDataProbe(),
            new SampleEncoder(new SourceVideoBytes(), new DownloadCommandBuilder(), new OfflineMuxer(), new VmafScorer()),
        );
        $output = $this->work . '/download.mp4';
        $request = new OfflineEncodeRequest(
            $video->getId(), 'dolby-vision-clip', (int) filesize($source), (int) filemtime($source), QualityTier::SOURCE, $codec,
            DownloadRateMode::Quality, 3, [], [], null, $keepHdr, null, $this->work . '/encode', $output, 2,
        );
        $monitor = $this->createStub(OfflineEncodeMonitorInterface::class);
        $monitor->method('proceed')->willReturn(true);
        $encode->encode($request, $monitor, self::qualified($devices ?? [self::lavapipe()]));

        return $output;
    }

    private function downloadVideo(string $source, string $encoder, LibplaceboDevice $device): DownloadVideo
    {
        $input = VideoSourceInput::file($source);

        return new DownloadVideo($input, self::libraryProbe($source), new HdrSideDataProbe()->probe($input), self::softwareEncoder($encoder), 8, false, libplacebo: $device);
    }

    private function encodeVideo(DownloadVideo $video): string
    {
        $work = $this->work;
        $name = bin2hex(random_bytes(4));
        $this->work = sprintf('%s/%s', $work, $name);
        mkdir($this->work);
        try {
            $output = $this->work . '/download.mp4';
            new OfflineMuxer()->join($this->encode($video), $video->encoder->codec, [], [], [], [], null, $output);

            return $output;
        } finally {
            $this->work = $work;
        }
    }

    /**
     * The lowest frame PSNR of the file against a reference clip, each through its filters. A tone
     * map reads the clip's own mastering metadata, so an SDR file is compared with its own source.
     */
    private static function lowestPsnr(string $output, string $outputFilters, string $reference, string $referenceFilters, ?LibplaceboDevice $device = null): float
    {
        $result = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            ...($device === null ? [] : LibplaceboChain::device($device->vaapiDevice)),
            '-i', $output, '-i', $reference,
            '-lavfi', sprintf('[0:v]%s,settb=1/25,setpts=N[a];[1:v]%s,settb=1/25,setpts=N[b];[a][b]psnr=shortest=1:stats_file=-', $outputFilters, $referenceFilters),
            '-f', 'null', '-',
        ], 300);
        self::assertSame(0, $result['code'], $result['error']);
        preg_match_all('/psnr_avg:(inf|[0-9.]+)/', $result['output'], $matches);
        self::assertCount(8, $matches[1]);

        return min(array_map(static fn (string $value): float => $value === 'inf' ? INF : (float) $value, $matches[1]));
    }

    /** @return list<string> the side data types the file's frames carry */
    private static function frameSideData(string $path): array
    {
        $frames = self::probe($path, ['-select_streams', 'v:0', '-show_entries', 'frame_side_data=side_data_type'])['frames'] ?? [];
        $types = [];
        foreach (is_array($frames) ? $frames : [] as $frame) {
            $types = [...$types, ...array_column($frame['side_data_list'] ?? [], 'side_data_type')];
        }

        return array_diff($types, ['H.26[45] User Data Unregistered SEI message']) |> array_unique(...) |> array_values(...);
    }

    /** A copy of the clip whose frame's RPU has one flipped byte, which fails its CRC. */
    private function corruptRpu(string $clip, int $frame): string
    {
        $bytes = (string) file_get_contents($clip);
        $offset = -1;
        for ($found = 0; $found <= $frame; $found++) {
            // An RPU is NAL unit type 62 with the RPU prefix 0x19.
            $offset = strpos($bytes, "\x7c\x01\x19", $offset + 1);
            self::assertNotFalse($offset, 'The clip carries an RPU per frame.');
        }
        $bytes[$offset + 60] = chr(ord($bytes[$offset + 60]) ^ 0xff);
        $path = $this->work . '/corrupt-rpu.mp4';
        file_put_contents($path, $bytes);

        return $path;
    }

    private function assertFailure(OfflineEncodeError $error, callable $encode, string $detail = ''): void
    {
        try {
            $encode();
            self::fail('The encode did not fail.');
        } catch (OfflineEncodeFailedException $failure) {
            self::assertSame($error, $failure->error, $failure->getMessage());
            self::assertStringContainsString($detail, $failure->getMessage());
        }
    }

    /** @param list<LibplaceboDevice> $devices */
    private static function qualified(array $devices): QualifiedDownloadEncoders
    {
        return new QualifiedDownloadEncoders(str_repeat('d', 32), [self::softwareEncoder('libx264'), self::softwareEncoder('libx265'), self::softwareEncoder('libsvtav1')], $devices);
    }

    private static function lavapipe(): LibplaceboDevice
    {
        return new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8], 'libx265' => [8, 10], 'libsvtav1' => [8, 10]]);
    }

    private static function sourceProbe(int $width, int $height): VideoProbeResult
    {
        return new VideoProbeResult(7200.0, $width, $height, 23.976, null, 'tv', 'yuv420p10le', 0, 'hevc', 2, 'aac', 48_000, false);
    }
}

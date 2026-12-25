<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Catalog\Domain\Model\Video;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\LibplaceboDevice;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\DTO\QualifiedDownloadEncoders;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeMonitorInterface;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\AacImplementationProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\CopiedAudioRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadSubtitles;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineDownloadEncode;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\Download\QualityLevels;
use App\Transcode\Infrastructure\FFmpeg\Download\SampleEncoder;
use App\Transcode\Infrastructure\FFmpeg\Download\SourceVideoBytes;
use App\Transcode\Infrastructure\FFmpeg\Download\VmafScorer;
use App\Transcode\Infrastructure\FFmpeg\FFprobeAdapter;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * Generated sources and the download pipeline's steps with the image's FFmpeg, for the download
 * media tests: the probes, the chunk plan and each chunk's encode, close and join.
 */
trait DownloadMedia
{
    private string $work;

    /** The constant-quality value each software encoder's quality mode takes here. */
    private const array QUALITY = ['libx264' => 23.0, 'libx265' => 28.0, 'libsvtav1' => 35.0, 'libvvenc' => 32.0];

    protected function setUp(): void
    {
        $this->work = sys_get_temp_dir() . '/baander-download-' . bin2hex(random_bytes(6));
        mkdir($this->work, 0755, true);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->work);
    }

    /** A copy of a BT.2020 PQ film whose stream names no colours; the container still does. */
    private static function withoutStreamColours(string $film, string $copy): string
    {
        self::ffmpeg([
            '-i', $film, '-c', 'copy', '-bsf:v', 'hevc_metadata=colour_primaries=2:transfer_characteristics=2:matrix_coefficients=2',
            '-color_primaries', 'bt2020', '-color_trc', 'smpte2084', '-colorspace', 'bt2020nc', '-tag:v', 'hvc1', $copy,
        ]);

        return $copy;
    }

    /** @param list<string> $arguments */
    private static function ffmpeg(array $arguments): void
    {
        $result = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', ...$arguments], 300);
        self::assertSame(0, $result['code'], $result['error']);
    }

    /**
     * @param list<string> $arguments the entries and options before the file
     * @return array<string, mixed>
     */
    private static function probe(string $path, array $arguments = ['-show_streams', '-show_format', '-show_chapters']): array
    {
        $result = ProcessExecutor::exec(['/usr/bin/ffprobe', '-v', 'error', '-of', 'json', ...$arguments, $path], 300);
        self::assertSame(0, $result['code'], $result['error']);

        /** @var array<string, mixed> */
        return json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);
    }

    private static function libraryProbe(string $path): VideoProbeResult
    {
        return new FFprobeAdapter(new JsonEncoder())->probeVideo($path);
    }

    private static function softwareEncoder(string $encoder): DownloadEncoder
    {
        $codec = match ($encoder) {
            'libx264' => 'h264',
            'libx265' => 'hevc',
            'libvvenc' => 'vvc',
            default => 'av1',
        };
        $modes = ['quality' => 'crf', 'bitrate' => 'vbr', 'size' => 'vbr'];

        return new DownloadEncoder($encoder, $codec, HardwareAccelerator::None, '', match ($codec) { 'h264' => [8 => $modes], 'vvc' => [10 => $modes], default => [8 => $modes, 10 => $modes] });
    }

    private function video(string $source, string $encoder, int $bitDepth = 8, bool $hdr = false, ?QualityTier $tier = null): DownloadVideo
    {
        $input = VideoSourceInput::file($source);

        return new DownloadVideo(
            $input,
            self::libraryProbe($source),
            new HdrSideDataProbe()->probe($input),
            self::softwareEncoder($encoder),
            $bitDepth,
            $hdr,
            $tier,
        );
    }

    /**
     * The whole encode over a source the catalog resolves to the file, with the image's FFmpeg.
     *
     * @param Video $video the catalog's video of the source, whose content hash is `content`
     */
    private function offlineEncode(Video $video, string $source, ?VideoSubtitleInventoryPort $inventory = null, ?LibraryMediaFilesInterface $files = null, ?ChunkPlanner $planner = null): OfflineDownloadEncode
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('findByUuid')->willReturn($video);
        $videos->method('getSourceMetadata')->willReturnCallback(static fn (): VideoSourceMetadata => self::sourceMetadata($video, $source));
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturn('ffmpeg');
        $commands = new DownloadCommandBuilder();
        $muxer = new OfflineMuxer();

        return new OfflineDownloadEncode(
            $videos,
            $settings,
            new AacImplementationProbe('/usr/bin/ffmpeg'),
            $planner ?? new ChunkPlanner(),
            $commands,
            $muxer,
            new HdrSideDataProbe(),
            new SampleEncoder(new SourceVideoBytes(), $commands, $muxer, new VmafScorer()),
            new DownloadSubtitles($inventory ?? $this->createStub(VideoSubtitleInventoryPort::class), $files ?? $this->createStub(LibraryMediaFilesInterface::class)),
            new CopiedAudioRate(),
        );
    }

    private static function sourceMetadata(Video $video, string $source): VideoSourceMetadata
    {
        return new VideoSourceMetadata(
            $video->getId(), $video->getPublicId()->toString(), $source, basename($source), (int) filesize($source), 'video/x-matroska',
            'content', 'matroska,webm', 'h264', 0, [], 640, 360, 24.0, 8.0,
        );
    }

    /** @param array<string, mixed> $choices the request's fields that differ from a standard-quality H.264 download of the source as it is */
    private function encodeRequest(Video $video, string $source, array $choices = []): OfflineEncodeRequest
    {
        clearstatcache(true, $source);

        return new OfflineEncodeRequest(...[
            'videoId' => $video->getId(),
            'sourceHash' => 'content',
            'sourceSize' => (int) filesize($source),
            'sourceModifiedAt' => (int) filemtime($source),
            'resolution' => QualityTier::SOURCE,
            'videoCodec' => 'h264',
            'rateMode' => DownloadRateMode::Quality,
            'rateValue' => QualityLevels::STANDARD,
            'audioStreams' => [],
            'copiedAudioStreams' => [],
            'subtitles' => [],
            'burnInSubtitle' => null,
            'keepHdr' => false,
            'pinnedEncoder' => null,
            'workDirectory' => $this->work . '/encode',
            'output' => $this->work . '/download.mp4',
            'threads' => 2,
            ...$choices,
        ]);
    }

    /** A monitor that never stops the encode. */
    private function monitor(): OfflineEncodeMonitorInterface
    {
        $monitor = $this->createStub(OfflineEncodeMonitorInterface::class);
        $monitor->method('proceed')->willReturn(true);

        return $monitor;
    }

    private static function lavapipe(): LibplaceboDevice
    {
        return new LibplaceboDevice('lavapipe', 'llvmpipe (LLVM 19.1.7, 256 bits)', '', ['libx264' => [8], 'libx265' => [8, 10], 'libsvtav1' => [8, 10]]);
    }

    /** @param list<LibplaceboDevice> $devices */
    private static function softwareEncoders(array $devices = []): QualifiedDownloadEncoders
    {
        return new QualifiedDownloadEncoders(str_repeat('d', 32), array_map(self::softwareEncoder(...), ['libx264', 'libx265', 'libsvtav1', 'libvvenc']), $devices);
    }

    private static function assertEncodeFails(OfflineEncodeError $error, callable $encode, string $detail = ''): void
    {
        try {
            $encode();
            self::fail('The encode did not fail.');
        } catch (OfflineEncodeFailedException $failure) {
            self::assertSame($error, $failure->error, $failure->getMessage());
            self::assertStringContainsString($detail, $failure->getMessage());
        }
    }

    /** Plans the video's chunks and encodes each one that remains at the encoder's quality-mode value. */
    private function encode(DownloadVideo $video, ?ChunkPlanner $planner = null): ChunkManifest
    {
        $planner ??= new ChunkPlanner();
        $manifest = ChunkManifest::create($this->work, $planner->plan($video->source, $video->probe->sourceTimestampOrigin, $this->work, frameRate: $video->probe->framerate));
        $this->encodeRemaining($manifest, $manifest->plan->constantRate ? $video : $video->withVariableRate());

        return $manifest;
    }

    /** Each chunk runs on its own thread count, as a download resumed under another slot setting does. */
    private function encodeRemaining(ChunkManifest $manifest, DownloadVideo $video): void
    {
        $builder = new DownloadCommandBuilder();
        $hash = $builder->parameterHash($video);
        $rate = ChunkRate::quality(self::QUALITY[$video->encoder->encoder]);
        foreach ($manifest->remaining($hash) as $chunk) {
            $result = ProcessExecutor::exec($builder->chunk($video, $chunk, $rate, $manifest->temporaryPath($chunk->index), 1 + $chunk->index % 3), 600);
            self::assertSame(0, $result['code'], $result['error']);
            $manifest->close($chunk, $hash, new OfflineMuxer()->chunkHeader($manifest->temporaryPath($chunk->index)));
        }
    }

    /**
     * The video's packets' presentation times in its time base, in presentation order.
     *
     * @return list<int>
     */
    private static function presentationTimes(string $path): array
    {
        $packets = self::probe($path, ['-select_streams', 'v:0', '-show_entries', 'packet=pts'])['packets'] ?? [];
        $times = array_map(static fn (array $packet): int => (int) $packet['pts'], is_array($packets) ? $packets : []);
        sort($times);

        return $times;
    }
}

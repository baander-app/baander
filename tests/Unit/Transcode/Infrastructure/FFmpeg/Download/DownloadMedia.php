<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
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

    /** Plans the video's chunks and encodes each one that remains at the encoder's quality-mode value. */
    private function encode(DownloadVideo $video, ?ChunkPlanner $planner = null): ChunkManifest
    {
        $planner ??= new ChunkPlanner();
        $manifest = ChunkManifest::create($this->work, $planner->plan($video->source, $video->probe->sourceTimestampOrigin, $this->work));
        $this->encodeRemaining($manifest, $video);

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

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadAudioCommand;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadRateControl;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadVideo;
use App\Transcode\Infrastructure\FFmpeg\Download\HdrSideDataProbe;
use App\Transcode\Infrastructure\FFmpeg\Download\MuxTrack;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Encodes a generated ten-minute source in the bitrate and the size mode with each software encoder,
 * chunk by chunk at the rates the budget loop sets, and joins each download with its audio track.
 * The picture runs 150 s each of a plain test pattern, heavy grain, light grain and the plain pattern
 * again, so the chunks need different rates for the same picture quality. The two modes encode side
 * by side, one chunk each at a time.
 */
final class DownloadBudgetMediaTest extends TestCase
{
    use DownloadMedia;

    /** The bitrate mode's rate over the whole file, in bits per second. */
    private const int BITRATE = 320_000;

    /** The size mode's target, in bytes. */
    private const int SIZE = 20_000_000;

    private static ?string $fixtureDirectory = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$fixtureDirectory !== null) {
            new Filesystem()->remove(self::$fixtureDirectory);
            self::$fixtureDirectory = null;
        }
    }

    #[DataProvider('encoders')]
    public function testTheBitrateModeLandsWithinFivePercentAndTheSizeModeWithinItsTarget(string $encoder): void
    {
        $source = self::source();
        $input = VideoSourceInput::file($source);
        $probe = self::libraryProbe($source);
        $plan = new ChunkPlanner()->plan($input, $probe->sourceTimestampOrigin, $this->work, frameRate: $probe->framerate);
        self::assertCount(5, $plan->chunks);
        $duration = $plan->duration();
        $audio = $this->work . '/audio-0.mp4';
        $track = $probe->audioStreams[0] ?? self::fail('The source has no audio track.');
        $command = new DownloadAudioCommand()->build($input, $track, 0, true, $plan->start(), $duration, $audio);
        self::assertSame(0, ProcessExecutor::exec($command, 300)['code']);
        $tracks = [['bytes' => (int) filesize($audio), 'frames' => self::frames($audio)]];
        $downloads = [];
        foreach ([DownloadRateMode::Bitrate->value => self::BITRATE, DownloadRateMode::Size->value => self::SIZE] as $mode => $target) {
            $control = new DownloadRateControl(DownloadRateMode::from($mode), $target, $plan, $plan->frameRate(), $tracks);
            $video = new DownloadVideo($input, $probe, new HdrSideDataProbe()->probe($input), self::softwareEncoder($encoder), 8, false, peakBitrate: $control->peakBitrate());
            mkdir($this->work . '/' . $mode);
            $downloads[$mode] = ['control' => $control, 'video' => $video, 'manifest' => ChunkManifest::create($this->work . '/' . $mode, $plan)];
        }

        $this->encodeSideBySide($downloads);
        $bitrate = $this->join($downloads[DownloadRateMode::Bitrate->value], $audio) * 8 / $duration / self::BITRATE;
        $size = $this->join($downloads[DownloadRateMode::Size->value], $audio) / self::SIZE;

        self::assertEqualsWithDelta(1.0, $bitrate, 0.05, sprintf('%s averaged %.4f of its rate.', $encoder, $bitrate));
        self::assertGreaterThanOrEqual(0.90, $size, sprintf('%s filled %.4f of its target size.', $encoder, $size));
        self::assertLessThanOrEqual(1.02, $size, sprintf('%s filled %.4f of its target size.', $encoder, $size));
    }

    /**
     * At its default tolerance SVT-AV1 gives its blurred pattern 87% of the rate. When libvvenc encodes
     * frames in parallel, which it chooses with more threads than the picture has rows of blocks, it gives
     * its pattern 24%.
     */
    #[TestWith(['libsvtav1', 'testsrc2=s=320x180:r=30:d=20,gblur=sigma=3', 200_000, 8, 2, DownloadRateControl::BITRATE_TOLERANCE])]
    #[TestWith(['libvvenc', 'testsrc2=s=640x360:r=30:d=20,noise=alls=20:allf=t', 800_000, 10, 6, 0.10])]
    public function testAShortDownloadGetsTheRateItIsAskedFor(string $encoder, string $picture, int $bitrate, int $bitDepth, int $threads, float $tolerance): void
    {
        $source = $this->work . '/short.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', $picture,
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '12', '-g', '60', '-pix_fmt', 'yuv420p', $source,
        ]);
        $input = VideoSourceInput::file($source);
        $probe = self::libraryProbe($source);
        $plan = new ChunkPlanner()->plan($input, $probe->sourceTimestampOrigin, $this->work, frameRate: $probe->framerate);
        self::assertCount(1, $plan->chunks);
        $output = $this->work . '/short.mp4';

        $command = new DownloadCommandBuilder()->chunk($this->video($source, $encoder, $bitDepth), $plan->chunks[0], ChunkRate::average(DownloadRateMode::Bitrate, $bitrate), $output, $threads);
        $result = ProcessExecutor::exec($command, 300);

        self::assertSame(0, $result['code'], $result['error']);
        self::assertEqualsWithDelta(1.0, self::bytes($output) * 8 / $plan->duration() / $bitrate, $tolerance);
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        yield 'libx264' => ['libx264'];
        yield 'libx265' => ['libx265'];
        yield 'libsvtav1' => ['libsvtav1'];
    }

    /**
     * Encodes each download's chunks in order, the next chunk of every download at once, each at the
     * rate its budget loop sets from the chunks it has closed.
     *
     * @param array<string, array{control: DownloadRateControl, video: DownloadVideo, manifest: ChunkManifest}> $downloads
     */
    private function encodeSideBySide(array $downloads): void
    {
        $builder = new DownloadCommandBuilder();
        do {
            $running = [];
            foreach ($downloads as ['control' => $control, 'video' => $video, 'manifest' => $manifest]) {
                $hash = $builder->parameterHash($video);
                $remaining = $manifest->remaining($hash);
                if ($remaining === []) {
                    continue;
                }
                $rate = $control->chunkRate($remaining[0], $remaining, $manifest->closedBytes($hash));
                $process = new Process($builder->chunk($video, $remaining[0], $rate, $manifest->temporaryPath($remaining[0]->index), 2), timeout: 900);
                $process->start();
                $running[] = [$manifest, $remaining[0], $hash, $process];
            }
            foreach ($running as [$manifest, $chunk, $hash, $process]) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $manifest->close($chunk, $hash, new OfflineMuxer()->chunkHeader($manifest->temporaryPath($chunk->index)));
            }
        } while ($running !== []);
    }

    /**
     * Joins a download's chunks with the audio track and encodes the last chunk again for as long as
     * the budget loop asks, as a download does before it is verified.
     *
     * @param array{control: DownloadRateControl, video: DownloadVideo, manifest: ChunkManifest} $download
     * @return int the joined file's bytes
     */
    private function join(array $download, string $audio): int
    {
        ['control' => $control, 'video' => $video, 'manifest' => $manifest] = $download;
        $builder = new DownloadCommandBuilder();
        $hash = $builder->parameterHash($video);
        $last = $manifest->plan->chunks[array_key_last($manifest->plan->chunks)];
        $lastBytes = static fn (): int => self::bytes($manifest->chunkPath($last->index));
        $rate = $control->chunkRate($last, [$last], $manifest->closedBytes($hash) - $lastBytes());
        $output = dirname($manifest->chunkPath(0)) . '/download.mp4';
        for ($retries = 0; ; $retries++) {
            new OfflineMuxer()->join($manifest, $video->encoder->codec, [new MuxTrack($audio, 'eng')], [], [], [], null, $output);
            $bytes = self::bytes($output);
            $rate = $control->retryRate($rate, $lastBytes(), $bytes, $retries);
            if (!$rate instanceof ChunkRate) {
                return $bytes;
            }
            $this->encodeChunk($builder, $video, $manifest, $hash, $last, $rate);
        }
    }

    private function encodeChunk(DownloadCommandBuilder $builder, DownloadVideo $video, ChunkManifest $manifest, string $hash, Chunk $chunk, ChunkRate $rate): void
    {
        $result = ProcessExecutor::exec($builder->chunk($video, $chunk, $rate, $manifest->temporaryPath($chunk->index), 2), 900);
        self::assertSame(0, $result['code'], $result['error']);
        $manifest->close($chunk, $hash, new OfflineMuxer()->chunkHeader($manifest->temporaryPath($chunk->index)));
    }

    private static function bytes(string $path): int
    {
        clearstatcache(true, $path);

        return (int) filesize($path);
    }

    /** The packets an MP4 file's audio track holds, from its index. */
    private static function frames(string $path): int
    {
        $streams = self::probe($path, ['-select_streams', 'a:0', '-show_entries', 'stream=nb_frames'])['streams'] ?? [];
        self::assertIsArray($streams);

        return (int) ($streams[0]['nb_frames'] ?? 0);
    }

    /**
     * Ten minutes of 256x144 at 23.976 fps with a keyframe every two seconds, generated once for the
     * class: 150 s each of a plain test pattern, heavy grain, light grain and the plain pattern, with
     * a mono AAC track.
     */
    private static function source(): string
    {
        self::$fixtureDirectory ??= sys_get_temp_dir() . '/baander-download-budget-' . bin2hex(random_bytes(6));
        $path = self::$fixtureDirectory . '/source.mkv';
        if (is_file($path)) {
            return $path;
        }
        @mkdir(self::$fixtureDirectory, 0755, true);
        $pattern = 'testsrc2=s=256x144:r=24000/1001:d=150';
        self::ffmpeg([
            '-f', 'lavfi', '-i', $pattern,
            '-f', 'lavfi', '-i', $pattern . ',noise=alls=16:allf=t+u',
            '-f', 'lavfi', '-i', $pattern . ',noise=alls=6:allf=t',
            '-f', 'lavfi', '-i', $pattern,
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=600',
            '-filter_complex', '[0:v][1:v][2:v][3:v]concat=n=4:v=1:a=0[v]', '-map', '[v]', '-map', '4:a',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '18', '-g', '48', '-keyint_min', '48', '-sc_threshold', '0', '-bf', '3', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '64k', '-ac', '1', $path,
        ]);

        return $path;
    }
}

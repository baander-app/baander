<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioStreamInfo;
use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkRate;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadAudioCommand;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadCommandBuilder;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadJoinError;
use App\Transcode\Infrastructure\FFmpeg\Download\DownloadJoinFailure;
use App\Transcode\Infrastructure\FFmpeg\Download\MuxTrack;
use App\Transcode\Infrastructure\FFmpeg\Download\OfflineMuxer;
use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Encodes a 23.976 fps source with B-frames in three chunks with each software encoder and joins them
 * with the image's FFmpeg. The joined file must hold every source frame once, at evenly spaced
 * timestamps, decode without errors and match its source frame for frame across the seams.
 */
final class DownloadChunkJoinMediaTest extends TestCase
{
    use DownloadMedia;

    /** 240 frames with a keyframe every 48: chunks of four seconds and a tail of two make three chunks. */
    private const int FRAMES = 240;

    /** A frame decoded beside its source frame stays above this PSNR in dB; a frame shifted at a seam falls below. */
    private const float MINIMUM_PSNR = 28.0;

    #[DataProvider('encoders')]
    public function testThreeChunksJoinIntoEverySourceFrameOnce(string $encoder): void
    {
        $source = $this->source();
        $video = $this->video($source, $encoder, $encoder === 'libvvenc' ? 10 : 8);
        $manifest = $this->encode($video, self::planner());

        self::assertSame([96, 96, 48], array_map(static fn (Chunk $chunk): int => $chunk->frames, $manifest->plan->chunks));
        $this->assertJoinsIntoTheSource($manifest, $source, $video->encoder->codec);
    }

    public function testAChunkKilledMidwayIsEncodedAgainAndTheJoinHoldsEveryFrameOnce(): void
    {
        $source = $this->source();
        $video = $this->video($source, 'libx265');
        $builder = new DownloadCommandBuilder();
        $hash = $builder->parameterHash($video);
        $manifest = ChunkManifest::create($this->work, self::planner()->plan($video->source, null, $this->work, frameRate: $video->probe->framerate));
        [$first, $second] = $manifest->plan->chunks;
        $encode = static fn (Chunk $chunk): array => $builder->chunk($video, $chunk, ChunkRate::quality(28.0), $manifest->temporaryPath($chunk->index), 2);
        self::assertSame(0, ProcessExecutor::exec($encode($first), 300)['code']);
        $manifest->close($first, $hash, new OfflineMuxer()->chunkHeader($manifest->temporaryPath(0)));
        // Read at the source's own rate, the encode runs about as long as its chunk's four seconds.
        $paced = $encode($second);
        array_splice($paced, array_search('-i', $paced, true), 0, ['-readrate', '1']);
        $process = new Process($paced);
        $process->start();
        while ($process->isRunning() && self::bytes($manifest->temporaryPath(1)) < 1) {
            usleep(10_000);
        }
        self::assertTrue($process->isRunning(), 'The encode is killed before it finishes: ' . $process->getErrorOutput());
        $process->signal(SIGKILL);
        $process->wait();

        self::assertFileDoesNotExist($manifest->chunkPath(1));
        self::assertSame([1, 2], array_map(static fn (Chunk $chunk): int => $chunk->index, ChunkManifest::load($this->work)?->remaining($hash) ?? []));
        $this->encodeRemaining($manifest, $video);
        self::assertSame([], ChunkManifest::load($this->work)?->remaining($hash));
        $this->assertJoinsIntoTheSource($manifest, $source, 'hevc');
    }

    public function testAChunkWhoseGlobalHeaderDiffersFailsTheJoin(): void
    {
        $source = $this->source();
        $video = $this->video($source, 'libx264');
        $manifest = $this->encode($video, self::planner());
        // At another level, as an unpinned level takes when a chunk's peak rate crosses a level
        // boundary, the last chunk's sequence parameter set differs; its frames still decode.
        $last = $manifest->plan->chunks[2];
        $command = new DownloadCommandBuilder()->chunk($video, $last, ChunkRate::quality(23.0), $manifest->chunkPath(2), 2);
        $command[array_search('-level:v', $command, true) + 1] = '3.2';
        self::assertSame(0, ProcessExecutor::exec($command, 300)['code']);

        try {
            new OfflineMuxer()->join($manifest, 'h264', [], [], [], [], null, $this->work . '/download.mp4');
            self::fail('The join accepted a chunk with another global header.');
        } catch (DownloadJoinFailure $failure) {
            self::assertSame(DownloadJoinError::ChunkHeader, $failure->error);
        }
        self::assertFileDoesNotExist($this->work . '/download.mp4');
    }

    public function testAChunkMissingFramesFailsTheJoin(): void
    {
        $source = $this->source();
        $video = $this->video($source, 'libx264');
        $manifest = $this->encode($video, self::planner());
        $first = $manifest->plan->chunks[0];
        $command = new DownloadCommandBuilder()->chunk($video, $first, ChunkRate::quality(23.0), $manifest->chunkPath(0), 2);
        $command[array_search('-frames:v', $command, true) + 1] = (string) ($first->frames - 1);
        self::assertSame(0, ProcessExecutor::exec($command, 300)['code']);

        $this->expectExceptionObject(new DownloadJoinFailure(DownloadJoinError::ChunkFrames, 'chunk 0 holds 95 frames, its plan 96'));
        new OfflineMuxer()->join($manifest, 'h264', [], [], [], [], null, $this->work . '/download.mp4');
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        yield 'libx264' => ['libx264'];
        yield 'libx265' => ['libx265'];
        yield 'libsvtav1' => ['libsvtav1'];
        yield 'libvvenc' => ['libvvenc'];
    }

    private function assertJoinsIntoTheSource(ChunkManifest $manifest, string $source, string $codec): void
    {
        $audio = $this->work . '/audio-0.mp4';
        $track = self::libraryProbe($source)->audioStreams[0];
        self::assertInstanceOf(AudioStreamInfo::class, $track);
        $command = new DownloadAudioCommand(aacImplementation: AacImplementation::Ffmpeg)->build(VideoSourceInput::file($source), $track, 0, false, $manifest->plan->start(), self::FRAMES * 1001 / 24000, $audio);
        self::assertSame(0, ProcessExecutor::exec($command, 300)['code']);
        $output = $this->work . '/download.mp4';

        new OfflineMuxer()->join($manifest, $codec, [new MuxTrack($audio, 'eng')], [], [], [], null, $output);

        if ($codec === 'vvc') {
            $stream = self::probe($output)['streams'][0];
            self::assertSame(['vvc', 'vvc1', 'yuv420p10le'], [$stream['codec_name'], $stream['codec_tag_string'], $stream['pix_fmt']]);
        }
        $times = self::presentationTimes($output);
        self::assertCount(self::FRAMES, $times);
        $steps = array_unique(array_map(static fn (int $time, int $next): int => $next - $time, array_slice($times, 0, -1), array_slice($times, 1)));
        self::assertCount(1, $steps, 'The frames are evenly spaced, without gaps or repeated timestamps.');
        $decode = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-i', $output, '-f', 'null', '-'], 300);
        self::assertSame(['code' => 0, 'error' => ''], ['code' => $decode['code'], 'error' => trim($decode['error'])]);
        self::assertGreaterThanOrEqual(self::MINIMUM_PSNR, self::lowestPsnr($output, $source));
        self::assertFileDoesNotExist($output . '.part');
    }

    /** The lowest PSNR of a decoded frame against the source frame of the same number. */
    private static function lowestPsnr(string $output, string $source): float
    {
        $result = ProcessExecutor::exec([
            '/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-i', $output, '-i', $source,
            '-lavfi', '[0:v]settb=1/1000,setpts=N[decoded];[1:v]settb=1/1000,setpts=N[source];[decoded][source]psnr=stats_file=-',
            '-f', 'null', '-',
        ], 300);
        preg_match_all('/^n:\d+ .*?\bpsnr_avg:(inf|[0-9.]+)/m', $result['output'] . $result['error'], $matches);
        self::assertCount(self::FRAMES, $matches[1]);

        return min(array_map(static fn (string $value): float => $value === 'inf' ? INF : (float) $value, $matches[1]));
    }

    private static function bytes(string $path): int
    {
        clearstatcache(true, $path);

        return (int) @filesize($path);
    }

    private static function planner(): ChunkPlanner
    {
        return new ChunkPlanner(chunkSeconds: 4.0, tailChunkSeconds: 2.0);
    }

    /** 23.976 fps with three B-frames and a keyframe every 48 frames, in Matroska's millisecond timestamps, with a stereo AAC track. */
    private function source(): string
    {
        $path = $this->work . '/source.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24000/1001:d=10.01',
            '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=10.01',
            '-c:v', 'libx264', '-g', '48', '-keyint_min', '48', '-sc_threshold', '0', '-bf', '3', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-ac', '2', '-frames:v', (string) self::FRAMES, $path,
        ]);

        return $path;
    }
}

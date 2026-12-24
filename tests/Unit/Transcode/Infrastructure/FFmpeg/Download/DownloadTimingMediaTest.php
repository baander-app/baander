<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\Download\Chunk;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkManifest;
use App\Transcode\Infrastructure\FFmpeg\Download\ChunkPlanner;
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

/**
 * Downloads sources whose packets do not tell how many frames a chunk holds or how long it lasts: damaged
 * frames, fields in packets of their own, and frames off the beat of the stated frame rate. Each joined
 * file must show every frame FFmpeg decodes from the source once, at the source's own time.
 */
final class DownloadTimingMediaTest extends TestCase
{
    use DownloadMedia;

    private const int SECONDS = 12;

    /** One tick of Matroska's millisecond time base, in seconds. */
    private const float TICK = 0.001;

    public function testAChunkLeavesOutTheFramesItsSourceLostAndTheTitleKeepsItsLength(): void
    {
        $damaged = $this->damaged(5);
        $video = $this->video($damaged, 'libx264');

        $manifest = $this->encode($video, self::planner());

        self::assertSame([100, 100, 100], array_map(static fn (Chunk $chunk): int => $chunk->frames, $manifest->plan->chunks));
        $decoded = count(self::shownTimes($damaged));
        self::assertLessThan(300, $decoded, 'FFmpeg decodes fewer frames than the source has packets.');
        self::assertSame([$decoded - 200, 100, 100], array_map($manifest->chunkFrames(...), [0, 1, 2]));
        $resumed = ChunkManifest::load($this->work);
        self::assertSame([], $resumed?->remaining(new DownloadCommandBuilder()->parameterHash($video)));
        $this->assertShowsTheSource($resumed, $damaged);
    }

    public function testAChunkThatLostTooManyFramesFails(): void
    {
        $video = $this->video($this->damaged(20), 'libx264');

        try {
            $this->encode($video, self::planner());
            self::fail('A chunk without a fifth of its frames closed.');
        } catch (DownloadJoinFailure $failure) {
            self::assertSame(DownloadJoinError::ChunkFrames, $failure->error);
        }
    }

    #[DataProvider('fieldCodings')]
    public function testFieldsInPacketsOfTheirOwnCountAsOneFrame(int $framePictureEvery): void
    {
        $raw = $this->work . '/fields.h264';
        $source = $this->work . '/fields.mkv';
        file_put_contents($raw, FieldCodedH264::stream(self::SECONDS * 25, $framePictureEvery));
        self::ffmpeg(['-framerate', '25', '-f', 'h264', '-i', $raw, '-c', 'copy', $this->work . '/fields.ts']);
        self::ffmpeg(['-i', $this->work . '/fields.ts', '-c', 'copy', $source]);

        $manifest = $this->encode($this->video($source, 'libx264'), self::planner());

        self::assertSame([100, 100, 100], array_map(static fn (Chunk $chunk): int => $chunk->frames, $manifest->plan->chunks));
        $this->assertShowsTheSource($manifest, $source);
    }

    /** @return iterable<string, array{int}> */
    public static function fieldCodings(): iterable
    {
        yield 'every frame in two fields' => [0];
        yield 'every third frame coded whole' => [3];
    }

    #[DataProvider('encoders')]
    public function testAFilmsThreeTwoPatternUnderTheVideoRateLastsAsLongAsItsFrames(string $encoder): void
    {
        $timed = $this->work . '/pattern.mp4';
        $source = $this->work . '/pattern.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=24000/1001:d=' . self::SECONDS, '-f', 'lavfi', '-i', 'sine=d=' . self::SECONDS,
            '-vf', 'settb=1001/60000,setpts=floor(2.5*N+0.5)', '-fps_mode', 'passthrough', '-enc_time_base', '1001/60000',
            '-c:v', 'libx264', '-g', '24', '-bf', '2', '-sc_threshold', '0', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $timed,
        ]);
        self::ffmpeg(['-i', $timed, '-c', 'copy', '-r', '30000/1001', $source]);
        $video = $this->video($source, $encoder, $encoder === 'libvvenc' ? 10 : 8);
        self::assertEqualsWithDelta(30000 / 1001, $video->probe->framerate, 0.001);

        $manifest = $this->encode($video, self::planner());

        self::assertFalse($manifest->plan->constantRate);
        self::assertEqualsWithDelta(self::SECONDS, $manifest->plan->duration(), 0.05);
        // VVC's frames lie on the stated rate's beat, at most half a frame off.
        $this->assertShowsTheSource($manifest, $source, $encoder === 'libvvenc' ? 0.017 : self::TICK);
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        yield 'libx264' => ['libx264'];
        yield 'libx265' => ['libx265'];
        yield 'libsvtav1' => ['libsvtav1'];
        yield 'libvvenc' => ['libvvenc'];
    }

    #[DataProvider('containers')]
    public function testAVariableRateSourceKeepsEachFramesTime(string $extension): void
    {
        $source = $this->work . '/variable.mp4';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=30:d=' . self::SECONDS, '-f', 'lavfi', '-i', 'sine=d=' . self::SECONDS,
            '-vf', "select='if(lt(t,6),1,not(mod(n,2)))'", '-fps_mode', 'passthrough', '-enc_time_base', '1/90000',
            '-c:v', 'libx264', '-g', '30', '-bf', '2', '-sc_threshold', '0', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $source,
        ]);
        if ($extension !== 'mp4') {
            self::ffmpeg(['-i', $source, '-c', 'copy', $this->work . '/variable.' . $extension]);
        }
        $source = $this->work . '/variable.' . $extension;

        $manifest = $this->encode($this->video($source, 'libx264'), self::planner());

        self::assertFalse($manifest->plan->constantRate);
        self::assertSame(6 * 30 + 6 * 15, $manifest->closedFrames());
        $this->assertShowsTheSource($manifest, $source);
    }

    /** @return iterable<string, array{string}> */
    public static function containers(): iterable
    {
        yield 'MP4' => ['mp4'];
        yield 'Matroska, in milliseconds' => ['mkv'];
    }

    public function testACopiedAudioTrackThatEndsSecondsBeforeTheVideoIsJoinedAsItIs(): void
    {
        $source = $this->work . '/early.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=6', '-f', 'lavfi', '-i', 'sine=d=3',
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $source,
        ]);
        $manifest = $this->encode($this->video($source, 'libx264'));

        $output = $this->join($manifest, $this->audio($source, $manifest->plan->start(), $manifest->plan->duration()));

        $ends = array_column(self::probe($output)['streams'], 'duration');
        self::assertEqualsWithDelta(6.0, (float) $ends[0], 0.05);
        self::assertEqualsWithDelta(3.0, (float) $ends[1], 0.05);
    }

    /** @return iterable<string, array{float}> */
    public static function audioDelays(): iterable
    {
        yield 'half a second' => [0.5];
        yield 'two seconds' => [2.0];
    }

    #[DataProvider('audioDelays')]
    public function testACopiedAudioTrackThatStartsAfterTheVideoKeepsItsDelay(float $delay): void
    {
        $source = $this->work . '/delayed.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=6', '-itsoffset', (string) $delay, '-f', 'lavfi', '-i', 'sine=d=3',
            '-map', '0:v', '-map', '1:a', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'ac3', $source,
        ]);
        $manifest = $this->encode($this->video($source, 'libx264'));

        $output = $this->join($manifest, $this->audio($source, $manifest->plan->start(), $manifest->plan->duration()));

        [$video, $audio] = self::probe($output)['streams'];
        self::assertEqualsWithDelta($delay, (float) $audio['start_time'] - (float) $video['start_time'], 0.01);
    }

    public function testAnAudioTrackThatRunsSecondsPastTheVideoFailsTheJoin(): void
    {
        $source = $this->work . '/late.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=2', '-f', 'lavfi', '-i', 'sine=d=5',
            '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $source,
        ]);
        $manifest = $this->encode($this->video($source, 'libx264'));

        try {
            $this->join($manifest, $this->audio($source, 0.0, 5.0));
            self::fail('The join accepted an audio track three seconds longer than the video.');
        } catch (DownloadJoinFailure $failure) {
            self::assertSame(DownloadJoinError::OutputDurations, $failure->error);
        }
    }

    /** Twelve seconds at 25 fps, a keyframe every second, with that many packets from the 60th overwritten. */
    private function damaged(int $packets): string
    {
        $intact = $this->work . '/intact.mkv';
        $damaged = $this->work . '/damaged.mkv';
        self::ffmpeg([
            '-f', 'lavfi', '-i', 'testsrc2=s=320x180:r=25:d=' . self::SECONDS, '-f', 'lavfi', '-i', 'sine=d=' . self::SECONDS,
            '-c:v', 'libx264', '-g', '25', '-bf', '2', '-sc_threshold', '0', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $intact,
        ]);
        self::ffmpeg(['-i', $intact, '-c', 'copy', '-bsf:v', sprintf("noise=amount='if(between(n,60,%d),1,0)'", 59 + $packets), $damaged]);

        return $damaged;
    }

    /** Joins the chunks with the source's audio, if any, and compares the file's frames and length with the source's. */
    private function assertShowsTheSource(ChunkManifest $manifest, string $source, float $tolerance = self::TICK): void
    {
        $plan = $manifest->plan;
        $audio = self::libraryProbe($source)->audioStreams === [] ? null : $this->audio($source, $plan->start(), $plan->duration());

        $output = $this->join($manifest, $audio);

        $expected = self::shownTimes($source);
        $actual = self::shownTimes($output);
        self::assertCount(count($expected), $actual);
        $offsets = array_map(static fn (float $time, float $shown): float => abs($time - $expected[0] - $shown), $expected, $actual);
        self::assertLessThanOrEqual($tolerance + 1e-6, max($offsets), 'Every frame shows at its time in the source.');
        foreach (self::probe($output)['streams'] as $stream) {
            self::assertEqualsWithDelta(self::SECONDS, (float) $stream['duration'], 0.1, $stream['codec_type']);
        }
        $decode = ProcessExecutor::exec(['/usr/bin/ffmpeg', '-nostdin', '-v', 'error', '-i', $output, '-f', 'null', '-'], 300);
        self::assertSame(['code' => 0, 'error' => ''], ['code' => $decode['code'], 'error' => trim($decode['error'])]);
    }

    private function join(ChunkManifest $manifest, ?string $audio): string
    {
        $output = $this->work . '/download.mp4';
        $codec = self::probe($manifest->chunkPath(0))['streams'][0]['codec_name'];
        new OfflineMuxer()->join($manifest, $codec, $audio === null ? [] : [new MuxTrack($audio, 'eng')], [], [], [], null, $output);

        return $output;
    }

    /** The source's audio track, copied over the video's length as a download copies it. */
    private function audio(string $source, float $start, float $duration): string
    {
        $path = $this->work . '/audio-0.mp4';
        $track = self::libraryProbe($source)->audioStreams[0];
        $command = new DownloadAudioCommand()->build(VideoSourceInput::file($source), $track, 0, true, $start, $duration, $path);
        self::assertContains('copy', $command);
        $result = ProcessExecutor::exec($command, 300);
        self::assertSame(0, $result['code'], $result['error']);

        return $path;
    }

    /**
     * When each frame FFmpeg decodes from the file shows, in seconds.
     *
     * @return list<float>
     */
    private static function shownTimes(string $path): array
    {
        $result = ProcessExecutor::exec([
            '/usr/bin/ffprobe', '-v', 'quiet', '-select_streams', 'V:0', '-show_entries', 'frame=best_effort_timestamp_time', '-of', 'json', $path,
        ], 300);
        /** @var array{frames: list<array{best_effort_timestamp_time: string}>} $probe */
        $probe = json_decode($result['output'], true, flags: JSON_THROW_ON_ERROR);

        return array_map(floatval(...), array_column($probe['frames'], 'best_effort_timestamp_time'));
    }

    private static function planner(): ChunkPlanner
    {
        return new ChunkPlanner(chunkSeconds: 4.0, tailChunkSeconds: 2.0);
    }
}

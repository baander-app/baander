<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Port\FFmpegPortInterface;
use App\Transcode\Application\Port\TranscodeStoragePortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\CopyAudioConversion;
use App\Transcode\Infrastructure\FFmpeg\CopySegmentArguments;
use App\Transcode\Infrastructure\FFmpeg\CopySourceTiming;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use App\Transcode\Infrastructure\Packaging\PublishedTrack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * A source with B-frames keeps its pictures and sounds together through a copy and an encode.
 *
 * The source flashes a white frame and sounds a 1 kHz beep together every 24 frames at 24000/1001 fps.
 * Each cue is placed on the timeline Chromium's Media Source parser uses: decode time from `tfdt`,
 * plus the signed composition offset from `trun`, less the first non-empty edit's media time from
 * the init segment and the representation's presentationTimeOffset. FFmpeg's own MP4 demuxer cannot
 * measure this: it gives these fragments' video PTS two frames, the reorder delay, after the decode
 * time plus composition offset they carry.
 */
final class BFramePresentationSyncMediaTest extends TestCase
{
    private const float FRAME_RATE = 24000 / 1001;
    private const float CUE_INTERVAL = 24 / self::FRAME_RATE;
    private const float SOURCE_DURATION = 12 * self::CUE_INTERVAL;
    private const int SAMPLE_RATE = 48000;

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-bframe-sync-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /** @return iterable<string, array{string, string, float, float, float}> */
    public static function presentations(): iterable
    {
        yield 'copy from the start' => ['copy', 'aac', 0.0, 0.0, 0.0];
        yield 'copy from a later keyframe' => ['copy', 'aac', 0.0, 4 * self::CUE_INTERVAL, 0.0];
        yield 'copy of AAC audible 15 ms after the video' => ['copy', 'aac', 0.0, 0.0, 0.015];
        yield 'copy of AAC audible 40 ms after the video' => ['copy', 'aac', 0.0, 0.0, 0.040];
        yield 'copy of AAC audible half a second after the video' => ['copy', 'aac', 0.0, 0.0, 0.5];
        yield 'copy converting AC-3 on a clock past zero' => ['copy', 'ac3', 10.0, 10.0, 0.0];
        yield 'copy converting AC-3 from a later keyframe' => ['copy', 'ac3', 10.0, 10.0 + 4 * self::CUE_INTERVAL, 0.0];
        yield 'copy converting AC-3 audible half a second after the video' => ['copy', 'ac3', 10.0, 10.0, 0.5];
        yield 'H.264 encode from the start' => ['libx264', 'aac', 0.0, 0.0, 0.0];
        yield 'H.264 encode from the second segment' => ['libx264', 'aac', 0.0, 6.0, 0.0];
        yield 'HEVC encode from the second segment' => ['libx265', 'aac', 0.0, 6.0, 0.0];
    }

    /**
     * @param string $producer `copy` or the software encoder
     * @param float $clock the source clock's start
     * @param float $start where the presentation starts, on the source clock
     * @param float $audioDelay how long after the video the source's audio becomes audible
     */
    #[DataProvider('presentations')]
    public function testFlashAndBeepPlayTogether(string $producer, string $audioCodec, float $clock, float $start, float $audioDelay): void
    {
        $source = $this->createSource($audioCodec, $clock, $audioDelay);
        $output = $this->directory . '/presentation';
        mkdir($output);
        $this->runMedia($producer === 'copy' ? $this->copy($source, $output, $start, $audioCodec) : $this->encode($producer, $source, $output, $start));

        $presentation = new PublishedPresentationReader()->read($output);
        self::assertNotNull($presentation);
        self::assertTrue($presentation->complete);
        $video = $presentation->track(MediaTrack::Video);
        $audio = $presentation->track(MediaTrack::Audio);
        self::assertNotNull($video);
        self::assertNotNull($audio);
        $flashes = $this->flashes($output, $video);
        $beeps = $this->beeps($output, $audio);

        // The cues are measured to the sample. The largest offset of a correct presentation here is the
        // 6 ms by which an encode from 6 seconds shows its first frame early, at zero.
        $tolerance = 0.010;
        $firstCue = ceil(($start - $clock) / self::CUE_INTERVAL - 0.01) * self::CUE_INTERVAL - ($start - $clock);
        self::assertGreaterThanOrEqual(5, count($flashes), json_encode($flashes, JSON_THROW_ON_ERROR));
        self::assertEqualsWithDelta($firstCue, $flashes[0], 0.5 / self::FRAME_RATE, 'The first cue at or after the start plays at its place on the timeline.');
        // A cue before the audio begins has no beep.
        foreach (array_filter($flashes, static fn(float $flash): bool => $flash + $start - $clock >= $audioDelay) as $flash) {
            $beep = self::nearest($beeps, $flash);
            self::assertEqualsWithDelta($flash, $beep, $tolerance, sprintf('The beep with the flash at %.3f s plays %.1f ms away from it.', $flash, ($beep - $flash) * 1000));
        }
    }

    /** @param list<float> $times */
    private static function nearest(array $times, float $target): float
    {
        self::assertNotSame([], $times);
        usort($times, static fn(float $a, float $b): int => abs($a - $target) <=> abs($b - $target));
        return $times[0];
    }

    private function createSource(string $audioCodec, float $clock, float $audioDelay): string
    {
        $source = $this->directory . '/source.mkv';
        $flash = "color=c=black:s=64x64:r=24000/1001,drawbox=c=white:t=fill:enable='eq(mod(n\\,24)\\,0)'";
        // A delayed beep source still sounds on the cues of the video's clock.
        $beep = sprintf(
            "aevalsrc='if(lt(mod(t+%.6F\\,%.6F)\\,0.03)\\,0.8*sin(2*PI*1000*t)\\,0)':s=%d:c=stereo",
            $audioDelay,
            self::CUE_INTERVAL,
            self::SAMPLE_RATE,
        );
        // Three B-frames with a pyramid reorder each picture up to two frames, and a fixed 48-frame
        // GOP puts a keyframe on every second cue.
        $this->runMedia(['/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', $flash, '-itsoffset', sprintf('%.6F', $audioDelay), '-f', 'lavfi', '-i', $beep, '-t', sprintf('%.6F', self::SOURCE_DURATION),
            '-c:v', 'libx264', '-threads', '1', '-bf', '3', '-g', '48', '-keyint_min', '48', '-sc_threshold', '0', '-pix_fmt', 'yuv420p',
            '-c:a', $audioCodec, '-b:a', '192k', '-output_ts_offset', sprintf('%.6F', $clock), $source]);
        $probe = json_decode($this->runMedia(['/usr/bin/ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=has_b_frames', '-of', 'json', $source]), true, 512, JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(1, $probe['streams'][0]['has_b_frames'], 'The source must reorder its pictures.');
        return $source;
    }

    /**
     * The copy converts its audio when the worker would: audio that is not AAC, or AAC that starts after
     * the boundary on the source probe's packets.
     *
     * @return list<string>
     */
    private function copy(string $source, string $output, float $boundary, string $audioCodec): array
    {
        $selection = new PresentationSelection('copy', 'source-hash', 0, 1, 'mp4');
        $probe = json_decode($this->runMedia(FFprobeArguments::video(VideoSourceInput::file($source))), true, 512, JSON_THROW_ON_ERROR);
        $converts = $audioCodec !== 'aac' || CopySourceTiming::fromProbe($probe, $selection)->audioStartsAfter($boundary);

        return new CopySegmentArguments()->build(
            VideoSourceInput::file($source),
            $selection,
            $output,
            $boundary,
            'h264',
            $converts ? new CopyAudioConversion(AudioProfile::streamingStereo(), AacImplementation::Ffmpeg, 'aformat=channel_layouts=stereo') : null,
        );
    }

    /** @return list<string> */
    private function encode(string $encoder, string $source, string $output, float $start): array
    {
        $tier = $encoder === 'libx265'
            ? new QualityTier('fixture', 64, 64, 100_000, 200_000, 200_000, 'hvc1', 'hvc1.1.6.L93.B0')
            : new QualityTier('fixture', 64, 64, 100_000, 200_000, 200_000, 'avc1', 'avc1.64000a');
        $probe = VideoProbeResult::fromProbeOutput(json_decode($this->runMedia(FFprobeArguments::video(VideoSourceInput::file($source))), true, 512, JSON_THROW_ON_ERROR));
        return new SegmentEncoder(
            new MediaExecutionPolicy(new DeploymentProfile()),
            $this->createStub(FFmpegPortInterface::class),
            $this->createStub(TranscodeStoragePortInterface::class),
            EncoderProfile::software($encoder),
        )->buildStreamArgs(
            VideoSourceInput::file($source),
            $tier,
            '',
            $output,
            (int) round($start / SegmentEncoder::getSegmentDuration()),
            audioFilters: 'aformat=channel_layouts=stereo',
            sourceDuration: $probe->videoEnd ?? 0.0,
        );
    }

    /** @return list<float> the presentation times of the white frames that follow a dark one, from zero */
    private function flashes(string $output, PublishedTrack $track): array
    {
        [$times] = $this->timeline($output, $track);
        sort($times);
        $frames = $this->decoded($output, $track, ['-vf', 'scale=4:4', '-fps_mode', 'passthrough', '-pix_fmt', 'gray', '-f', 'rawvideo']);
        self::assertSame(count($times) * 16, strlen($frames), 'Every listed sample decodes to one frame.');
        $flashes = [];
        $dark = true;
        foreach (str_split($frames, 16) as $index => $frame) {
            $white = array_sum(unpack('C*', $frame)) / 16 > 128;
            if ($white && $dark && $times[$index] >= 0.0) {
                $flashes[] = $times[$index];
            }
            $dark = !$white;
        }
        return $flashes;
    }

    /** @return list<float> the presentation times at which the beeps start, from zero */
    private function beeps(string $output, PublishedTrack $track): array
    {
        [, $firstDecodeTime] = $this->timeline($output, $track);
        $samples = unpack('g*', $this->decoded($output, $track, ['-ac', '1', '-f', 'f32le']));
        self::assertIsArray($samples);
        $beeps = [];
        $quiet = self::SAMPLE_RATE;
        foreach (array_values($samples) as $index => $sample) {
            $loud = abs($sample) > 0.25;
            $time = $firstDecodeTime + $index / self::SAMPLE_RATE;
            if ($loud && $quiet >= self::SAMPLE_RATE / 10 && $time >= -0.5 / self::FRAME_RATE) {
                $beeps[] = $time;
            }
            $quiet = $loud ? 0 : $quiet + 1;
        }
        return $beeps;
    }

    /**
     * Decodes every sample of a track, edit list ignored, in presentation order.
     *
     * @param list<string> $outputOptions
     */
    private function decoded(string $output, PublishedTrack $track, array $outputOptions): string
    {
        $joined = $output . '/joined-' . $track->representationId . '.mp4';
        file_put_contents($joined, file_get_contents($output . '/' . $track->initFile));
        foreach ($track->segments as $segment) {
            file_put_contents($joined, file_get_contents($output . '/' . $segment->file), FILE_APPEND);
        }
        return $this->runMedia(['/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-xerror',
            '-ignore_editlist', '1', '-i', $joined, '-map', '0:0', ...$outputOptions, '-']);
    }

    /**
     * Places a track's samples on the presentation timeline: decode time plus the signed composition
     * offset, less the first edit's media time and the presentationTimeOffset.
     *
     * @return array{list<float>, float} each sample's composition time and the first sample's decode time
     */
    private function timeline(string $output, PublishedTrack $track): array
    {
        $init = (string) file_get_contents($output . '/' . $track->initFile);
        $trak = $this->box($init, ['moov', 'trak']);
        $mdhd = $this->box($init, ['mdia', 'mdhd'], $trak);
        self::assertSame($track->timescale, $this->uint32($init, $mdhd[0] + (ord($init[$mdhd[0]]) === 1 ? 20 : 12)));
        $shift = $track->presentationTimeOffset + $this->editMediaTime($init, $trak);
        $times = [];
        $firstDecodeTime = null;
        foreach ($track->segments as $segment) {
            $fragment = (string) file_get_contents($output . '/' . $segment->file);
            $traf = $this->box($fragment, ['moof', 'traf']);
            $tfdt = $this->box($fragment, ['tfdt'], $traf);
            $decodeTime = ord($fragment[$tfdt[0]]) === 1 ? $this->int64($fragment, $tfdt[0] + 4) : $this->uint32($fragment, $tfdt[0] + 4);
            $firstDecodeTime ??= ($decodeTime - $shift) / $track->timescale;
            foreach ($this->samples($fragment, $traf) as [$duration, $compositionOffset]) {
                $times[] = ($decodeTime + $compositionOffset - $shift) / $track->timescale;
                $decodeTime += $duration;
            }
        }
        self::assertNotNull($firstDecodeTime);
        return [$times, $firstDecodeTime];
    }

    /** @param array{int, int} $trak */
    private function editMediaTime(string $init, array $trak): int
    {
        $edts = $this->box($init, ['edts'], $trak, required: false);
        if ($edts === null) {
            return 0;
        }
        $elst = $this->box($init, ['elst'], $edts);
        $version = ord($init[$elst[0]]);
        $count = $this->uint32($init, $elst[0] + 4);
        for ($index = 0, $entry = $elst[0] + 8; $index < $count; $index++, $entry += $version === 1 ? 20 : 12) {
            $mediaTime = $version === 1 ? $this->int64($init, $entry + 8) : $this->int32($init, $entry + 4);
            // An empty edit delays the track; Chromium ignores it and FFmpeg writes none here.
            if ($mediaTime >= 0) {
                return $mediaTime;
            }
        }
        return 0;
    }

    /**
     * @param array{int, int} $traf
     * @return list<array{int, int}> each sample's duration and signed composition offset
     */
    private function samples(string $fragment, array $traf): array
    {
        $tfhd = $this->box($fragment, ['tfhd'], $traf);
        $flags = $this->uint32($fragment, $tfhd[0]) & 0xFFFFFF;
        $offset = $tfhd[0] + 8 + (($flags & 0x1) !== 0 ? 8 : 0) + (($flags & 0x2) !== 0 ? 4 : 0);
        $defaultDuration = ($flags & 0x8) !== 0 ? $this->uint32($fragment, $offset) : null;
        $trun = $this->box($fragment, ['trun'], $traf);
        $version = ord($fragment[$trun[0]]);
        $flags = $this->uint32($fragment, $trun[0]) & 0xFFFFFF;
        $count = $this->uint32($fragment, $trun[0] + 4);
        $offset = $trun[0] + 8 + (($flags & 0x1) !== 0 ? 4 : 0) + (($flags & 0x4) !== 0 ? 4 : 0);
        $samples = [];
        for ($index = 0; $index < $count; $index++) {
            $duration = ($flags & 0x100) !== 0 ? $this->uint32($fragment, $offset) : $defaultDuration;
            self::assertNotNull($duration, 'Each sample names its duration in the fragment.');
            $offset += (($flags & 0x100) !== 0 ? 4 : 0) + (($flags & 0x200) !== 0 ? 4 : 0) + (($flags & 0x400) !== 0 ? 4 : 0);
            $compositionOffset = 0;
            if (($flags & 0x800) !== 0) {
                $compositionOffset = $version === 1 ? $this->int32($fragment, $offset) : $this->uint32($fragment, $offset);
                $offset += 4;
            }
            $samples[] = [$duration, $compositionOffset];
        }
        return $samples;
    }

    /**
     * The payload range of the box reached by a path of box types.
     *
     * @param list<string> $path
     * @param array{int, int}|null $within
     * @return ($required is true ? array{int, int} : array{int, int}|null)
     */
    private function box(string $data, array $path, ?array $within = null, bool $required = true): ?array
    {
        [$start, $end] = $within ?? [0, strlen($data)];
        foreach ($path as $type) {
            $found = null;
            for ($offset = $start; $offset + 8 <= $end; $offset += $size) {
                $size = $this->uint32($data, $offset);
                $header = 8;
                if ($size === 1) {
                    $size = $this->int64($data, $offset + 8);
                    $header = 16;
                }
                self::assertGreaterThanOrEqual($header, $size, 'The MP4 box sizes are valid.');
                if (substr($data, $offset + 4, 4) === $type) {
                    $found = [$offset + $header, $offset + $size];
                    break;
                }
            }
            if ($found === null) {
                self::assertFalse($required, 'The MP4 has a ' . $type . ' box.');
                return null;
            }
            [$start, $end] = $found;
        }
        return [$start, $end];
    }

    private function uint32(string $data, int $offset): int
    {
        return self::integer('N', $data, $offset);
    }

    private function int32(string $data, int $offset): int
    {
        $value = $this->uint32($data, $offset);
        return $value >= 0x80000000 ? $value - 0x100000000 : $value;
    }

    /** Reads 64 bits as PHP's signed integer, which an `elst` media time also is. */
    private function int64(string $data, int $offset): int
    {
        return self::integer('J', $data, $offset);
    }

    private static function integer(string $format, string $data, int $offset): int
    {
        $value = $offset + ($format === 'J' ? 8 : 4) <= strlen($data) ? unpack($format, $data, $offset) : false;
        return is_array($value) && is_int($value[1]) ? $value[1] : throw new \RuntimeException('The MP4 ends inside a box.');
    }

    /** @param list<string> $arguments */
    private function runMedia(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
        return $process->getOutput();
    }
}

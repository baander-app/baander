<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download\DrawnSubtitles;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Streams with a subtitle of the source drawn into the picture. */
final class StreamSubtitleMediaTest extends TestCase
{
    use DrawnSubtitles;

    private const array ENCODING = ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p'];

    /** The luma of each subtitle on a BT.709 picture, as a share of the signal range. */
    private const array LUMA = ['ass' => 0.886, 'hdmv_pgs_subtitle' => 1.0, 'dvd_subtitle' => 0.7874];

    /** @return iterable<string, array{string, list<string>, QualityTier, float}> the subtitle, the video's encoding, the tier and the glyph's coded width */
    public static function pictures(): iterable
    {
        $frame = 'color=c=0x202020:s=640x360:r=24:d=8';
        $bt709 = ['-bsf:v', 'h264_metadata=colour_primaries=1:transfer_characteristics=1:matrix_coefficients=1'];
        $hdr = static fn (string $transfer): array => [$frame, '-vf', sprintf('format=yuv420p10le,setparams=color_primaries=bt2020:color_trc=%s:colorspace=bt2020nc:range=tv', $transfer), '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error'];
        foreach (array_keys(self::LUMA) as $key) {
            yield $key => [$key, [$frame, ...self::ENCODING, ...$bt709], QualityTier::p360(), 1.0];
            yield $key . ', at the source\'s size' => [$key, [$frame, ...self::ENCODING, ...$bt709], QualityTier::named('source', 640, 360), 1.0];
            yield $key . ', on a larger picture' => [$key, ['color=c=0x202020:s=1280x720:r=24:d=8', ...self::ENCODING, ...$bt709], QualityTier::p360(), 1.0];
            yield $key . ', on PQ' => [$key, $hdr('smpte2084'), QualityTier::p360(), 1.0];
            yield $key . ', on HLG' => [$key, $hdr('arib-std-b67'), QualityTier::p360(), 1.0];
            yield $key . ', anamorphic' => [$key, [$frame, '-vf', 'setsar=4/3', ...self::ENCODING, ...$bt709], QualityTier::p360(), 0.75];
        }
        yield 'ass, on a film without its bars' => ['ass', ['color=c=0x202020:s=640x272:r=24:d=8', ...self::ENCODING, ...$bt709], QualityTier::p360(), 272 / 360];
    }

    /** @param list<string> $picture */
    #[DataProvider('pictures')]
    public function testASubtitleIsDrawnWhenAndWhereTheSourceShowsIt(string $key, array $picture, QualityTier $tier, float $glyphWidth): void
    {
        [, $source] = $this->source($picture);

        foreach ([null, 1] as $segment) {
            $output = $this->streamed($source, $key, $tier, $segment);

            $this->assertStairs($output, self::LUMA[$key], glyph: $key === 'ass', glyphWidth: $glyphWidth, from: ($segment ?? 0) * 6.0);
        }
    }

    /** @return iterable<string, array{list<string>, bool}> the film's encoding and whether FFmpeg finds the canvas before the first cue */
    public static function croppedFilms(): iterable
    {
        yield 'a canvas known at the start' => [self::ENCODING, true];
        // FFmpeg reads five megabytes to learn the streams, less than a second of this one.
        yield 'a canvas known from the first cue' => [['-c:v', 'rawvideo', '-pix_fmt', 'yuv420p'], false];
    }

    /** @param list<string> $encoding */
    #[DataProvider('croppedFilms')]
    public function testABluRayCanvasOverACroppedFilmStaysWholeInThePicture(array $encoding, bool $known): void
    {
        [, $source] = $this->source(['color=c=0x202020:s=640x272:r=24:d=8', ...$encoding]);
        self::assertSame($known, isset(self::probe($source)['streams'][self::STREAMS['hdmv_pgs_subtitle']]['width']));

        [$luma] = $this->luma($this->streamed($source, 'hdmv_pgs_subtitle', QualityTier::p360()), [2.0]);

        // The tier's frame shows at 847x360; the 640x360 canvas covers 484 of its 640 columns, from the 78th.
        $at = static fn (int $x, int $y): float => $luma[$y][78 + (int) round($x * 272 / 360)];
        self::assertGreaterThan(0.9, $at(80, 62));
        self::assertLessThan(0.2, $at(110, 62));
        self::assertGreaterThan(0.9, $at(150, 94));
        self::assertLessThan(0.2, $at(200, 94));
    }

    /** @return iterable<string, array{string, int}> the subtitle and its correction in milliseconds */
    public static function corrections(): iterable
    {
        foreach (array_keys(self::LUMA) as $key) {
            yield $key . ' later' => [$key, 500];
            yield $key . ' earlier' => [$key, -500];
        }
    }

    #[DataProvider('corrections')]
    public function testACorrectionMovesTheSubtitleAlsoAfterASeek(string $key, int $offsetMs): void
    {
        [, $source] = $this->source();

        foreach ([null, 1] as $segment) {
            // The second cue lasts from 5 s to 7 s.
            $end = 7.0 + $offsetMs / 1000 - ($segment ?? 0) * 6.0;
            $frames = $this->luma($this->streamed($source, $key, QualityTier::p360(), $segment, $offsetMs), [$end - 0.2, $end + 0.2]);

            [$x, $y] = $key === 'ass' ? [73, 62] : [80, 62];
            self::assertGreaterThan(0.6, $frames[0][$y][$x]);
            self::assertLessThan(0.2, $frames[1][$y][$x]);
        }
    }

    /** @return iterable<string, array{string, string}> the image stream and the film's frame rate */
    public static function longFilms(): iterable
    {
        foreach (['hdmv_pgs_subtitle', 'dvd_subtitle'] as $key) {
            yield $key => [$key, '24'];
            // FFmpeg copies the timestamps of a video with less than one frame per second.
            yield $key . ' in a slideshow' => [$key, '1/2'];
        }
    }

    /** The cues last from 41 s to 43 s and from 45 s to 47 s, and the stream starts at 42 s. */
    #[DataProvider('longFilms')]
    public function testAStreamThatStartsLateShowsTheCueItStartsIn(string $key, string $rate): void
    {
        $source = $this->work . '/long.mkv';
        self::ffmpeg([
            '-itsoffset', '4', '-f', 'lavfi', '-i', sprintf('color=c=0x202020:s=640x360:r=%s:d=52', $rate), '-itsoffset', '44', '-i', self::FIXTURES . '/qualification.mkv',
            '-itsoffset', '4', '-f', 'lavfi', '-i', 'anullsrc=d=52', '-map', '0:v', '-map', '1:3', '-map', '1:6', '-map', '1:7', '-map', '2:a',
            '-c:a', 'aac', '-g', $rate === '24' ? '48' : '1', '-bf', '0', ...self::ENCODING,
            '-bsf:v', 'h264_metadata=colour_primaries=1:transfer_characteristics=1:matrix_coefficients=1', '-c:s', 'copy', $source,
        ]);

        self::assertSame($rate === '24' ? null : 4.0, $this->videoProbe($source)->sourceTimestampOrigin);
        self::assertSame([true, false, true, false], $this->shown($this->streamed($source, $key, QualityTier::p360(), 7), [0.5, 2.5, 4.5, 6.5]));
    }

    /** @return iterable<string, array{string}> */
    public static function subtitles(): iterable
    {
        foreach (array_keys(self::LUMA) as $key) {
            yield $key => [$key];
        }
        yield 'webvtt' => ['webvtt'];
    }

    /** The fixture's cues lie three seconds earlier here: the first ends as the picture starts, the second lasts from 2 s to 4 s. */
    #[DataProvider('subtitles')]
    public function testACueBeforeThePictureMovesNoOther(string $key): void
    {
        $source = $this->work . '/early.mkv';
        self::ffmpeg([
            '-itsoffset', '4', '-f', 'lavfi', '-i', 'color=c=0x202020:s=640x360:r=24:d=6', '-itsoffset', '1', '-i', self::FIXTURES . '/qualification.mkv',
            '-map', '0:v', '-map', '1:3', '-map', '1:6', '-map', '1:7', '-map', '1:t', '-g', '24', ...self::ENCODING, '-c:s', 'copy', '-c:t', 'copy', $source,
        ]);

        self::assertSame([false, false, true, true, false], $this->shown($this->streamed($source, $key, QualityTier::p360()), [0.2, 1.8, 2.2, 3.8, 4.2]));
    }

    /**
     * Whether a file of a dark film shows a subtitle at some times, in ascending order.
     *
     * @param list<float> $times
     * @return list<bool>
     */
    private function shown(string $file, array $times): array
    {
        return array_map(static fn (array $lines): bool => max(array_map(max(...), $lines)) > 0.6, $this->luma($file, $times));
    }

    private function videoProbe(string $source): VideoProbeResult
    {
        $probe = $this->execute(FFprobeArguments::video(VideoSourceInput::file($source)));

        return json_decode($probe, true, flags: JSON_THROW_ON_ERROR) |> VideoProbeResult::fromProbeOutput(...);
    }

    /** The stream's video as one file whose time starts at the segment's. */
    private function streamed(string $source, string $key, QualityTier $tier, ?int $segment = null, int $offsetMs = 0): string
    {
        $input = VideoSourceInput::file($source);
        $probe = $this->videoProbe($source);
        $encoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software('libx264'));
        $output = sprintf('%s/stream-%d', $this->work, $segment ?? 0);
        mkdir($output);
        $this->execute($encoder->buildStreamArgs(
            $input,
            $tier,
            $encoder->buildVideoFilters($probe, $tier),
            $output,
            $segment,
            hasAudio: false,
            sourceFrameRate: $probe->framerate,
            sourceTimestampOrigin: $probe->sourceTimestampOrigin,
            sourceDuration: $probe->videoEnd ?? 0.0,
            subtitleBurnIn: $this->burnIn($input, $probe, $key, $offsetMs),
            sourceStartTime: $probe->containerStartTime,
            sourceFrame: $probe->frame(),
        ));
        $video = new PublishedPresentationReader()->read($output)?->track(MediaTrack::Video);
        self::assertNotNull($video);
        $file = $output . '/published.mp4';
        file_put_contents($file, array_map(static fn (string $name): string => (string) file_get_contents($output . '/' . $name), [$video->initFile, ...array_column($video->segments, 'file')]));

        return $file;
    }

    /** The subtitle as playback prepares it: text as a script of its own, an image stream from the source. */
    private function burnIn(VideoSourceInput $source, VideoProbeResult $probe, string $key, int $offsetMs): SubtitleBurnIn
    {
        if (!in_array($key, ['ass', 'webvtt'], true)) {
            return new SubtitleBurnIn($source->path, true, self::STREAMS[$key], offsetMs: $offsetMs, coversFrame: $key === 'dvd_subtitle');
        }
        $script = $this->work . '/prepared.' . $key;
        $fonts = $this->work . '/fonts';
        if (!is_dir($fonts)) {
            mkdir($fonts);
        }
        $this->execute(FFmpegArguments::subtitleAssetsExtraction($source, [
            ['streamIndex' => self::STREAMS['ass'], 'format' => $key === 'ass' ? 'ass' : 'vtt', 'path' => $script],
            ['streamIndex' => self::FONT_STREAM, 'format' => 'font', 'path' => $fonts . '/font.ttf'],
        ], $probe->sourceTimestampOrigin));

        return new SubtitleBurnIn($script, fontsDirectory: $fonts, offsetMs: $offsetMs);
    }

    /** @param list<string> $command */
    private function execute(array $command): string
    {
        return new Process($command, timeout: 60)->mustRun()->getOutput();
    }
}

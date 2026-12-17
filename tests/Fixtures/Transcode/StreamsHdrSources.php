<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use Symfony\Component\Process\Process;

/**
 * Generates PQ BT.2020 sources that carry HDR10 mastering display and content light metadata, streams
 * them through a SegmentEncoder command and reads the HDR metadata a file carries. The test creates
 * and removes $directory.
 */
trait StreamsHdrSources
{
    private const string MASTERING_DISPLAY = 'G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1)';

    private const array HDR_METADATA = ['Mastering display metadata', 'Content light level metadata'];

    private const array X265_HDR10 = ['-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast',
        '-x265-params', 'log-level=error:hdr10=1:master-display=' . self::MASTERING_DISPLAY . ':max-cll=1000,400'];

    private string $directory;

    /**
     * One second of 10-bit PQ BT.2020 video in Matroska. x265 writes the metadata as SEI messages, and the
     * second encode, fed frames that carry it, writes it into the track and its own bitstream.
     *
     * @param list<string>|null $encode the second encode's codec options; x265's when null
     */
    private function hdrSource(string $size, ?array $encode = null): string
    {
        $first = $this->directory . '/first.mkv';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=s=' . $size . ':r=24:d=1',
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv',
            ...self::X265_HDR10, $first]);
        $source = $this->directory . '/source.mkv';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $first, ...($encode ?? self::X265_HDR10), $source]);
        $track = $this->probe($source, ['-show_streams'])['streams'][0];
        self::assertSame(self::HDR_METADATA, self::hdrMetadata($track['side_data_list'] ?? []), 'The source track carries HDR metadata.');

        return $source;
    }

    private function libraryProbe(string $source): VideoProbeResult
    {
        $probe = VideoProbeResult::fromProbeOutput(json_decode($this->runMedia(FFprobeArguments::video(VideoSourceInput::file($source))), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($probe->isHdr());

        return $probe;
    }

    /** Runs the streaming command and returns its video's initialization and first media segment as one file. */
    private function stream(SegmentEncoder $encoder, string $source, QualityTier $tier, string $filters): string
    {
        $output = $this->directory . '/output';
        mkdir($output);
        $this->runMedia($encoder->buildStreamArgs(VideoSourceInput::file($source), $tier, $filters, $output, hasAudio: false));
        $video = new PublishedPresentationReader()->read($output)?->track(MediaTrack::Video);
        self::assertNotNull($video);
        self::assertNotEmpty($video->segments);
        $published = $this->directory . '/published.mp4';
        file_put_contents($published, file_get_contents($output . '/' . $video->initFile) . file_get_contents($output . '/' . $video->segments[0]->file));

        return $published;
    }

    /**
     * The HDR metadata that the frames of the file's video bitstream carry, read from the elementary
     * stream alone so that no container metadata reaches the decoder.
     *
     * @param string $format the elementary stream's muxer and demuxer, such as h264, hevc or obu
     * @return list<string>
     */
    private function elementaryStreamHdrMetadata(string $path, string $format): array
    {
        $elementary = $path . '.' . $format;
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, '-map', '0:v:0', '-c', 'copy', '-f', $format, $elementary]);
        $frames = $this->probe($elementary, ['-f', $format, '-show_frames'])['frames'] ?? [];
        self::assertNotEmpty($frames);

        return array_merge(...array_map(static fn (array $frame): array => $frame['side_data_list'] ?? [], $frames))
            |> self::hdrMetadata(...);
    }

    /**
     * @param list<array<string, mixed>> $sideData
     * @return list<string> the HDR metadata types among the side data, in the order of HDR_METADATA
     */
    private static function hdrMetadata(array $sideData): array
    {
        return array_intersect(self::HDR_METADATA, array_column($sideData, 'side_data_type')) |> array_values(...);
    }

    /**
     * @param list<string> $arguments the options before the file
     * @return array<string, mixed>
     */
    private function probe(string $path, array $arguments): array
    {
        return json_decode($this->runMedia(['/usr/bin/ffprobe', '-v', 'error', '-of', 'json', ...$arguments, $path]), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $arguments */
    private function runMedia(array $arguments): string
    {
        $process = new Process($arguments);
        $process->setTimeout(60);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());

        return $process->getOutput();
    }
}

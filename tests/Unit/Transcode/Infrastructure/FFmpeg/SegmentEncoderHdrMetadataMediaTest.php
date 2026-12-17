<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\DTO\MediaTrack;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\FFprobeArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use App\Transcode\Infrastructure\Packaging\PublishedPresentationReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Streams a generated PQ BT.2020 HEVC source whose Matroska track and SEI messages both carry HDR10
 * mastering display and content light metadata, and reads the published video's sample entry and
 * elementary stream. The encoder writes the metadata the filter graph hands it into both, so a picture
 * tone-mapped to BT.709 must reach the encoder without it, and an encode without a tone map keeps it.
 */
final class SegmentEncoderHdrMetadataMediaTest extends TestCase
{
    private const string MASTERING_DISPLAY = 'G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1)';

    private const array HDR_METADATA = ['Mastering display metadata', 'Content light level metadata'];

    private const array ELEMENTARY_FORMATS = ['libx264' => 'h264', 'libx265' => 'hevc', 'libsvtav1' => 'obu'];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-hdr-metadata-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('encoders')]
    public function testAStreamToneMappedToBt709CarriesNoHdrMetadata(string $codec): void
    {
        $source = $this->source();
        $probe = $this->libraryProbe($source);
        $encoder = self::encoder($codec);
        $tier = QualityTier::source($probe->width, $probe->height);
        $filters = $encoder->buildVideoFilters($probe, $tier);
        self::assertStringContainsString('tonemap=', $filters);

        $published = $this->stream($encoder, $source, $tier, $filters);

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame(['bt709', 'bt709', 'bt709'], [$stream['color_primaries'], $stream['color_transfer'], $stream['color_space']]);
        self::assertSame([], self::hdrMetadata($stream['side_data_list'] ?? []), 'The sample entry carries no HDR metadata.');
        self::assertSame([], $this->elementaryStreamHdrMetadata($published, $codec), 'No frame carries HDR metadata.');
    }

    #[DataProvider('encoders')]
    public function testAStreamWithoutAToneMapKeepsTheHdrMetadata(string $codec): void
    {
        $source = $this->source();
        $probe = $this->libraryProbe($source);

        $published = $this->stream(self::encoder($codec), $source, QualityTier::source($probe->width, $probe->height), '');

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame('smpte2084', $stream['color_transfer']);
        self::assertSame(self::HDR_METADATA, self::hdrMetadata($stream['side_data_list'] ?? []));
        self::assertSame(self::HDR_METADATA, $this->elementaryStreamHdrMetadata($published, $codec));
    }

    /** @return iterable<string, array{string}> */
    public static function encoders(): iterable
    {
        yield 'H.264' => ['libx264'];
        yield 'HEVC' => ['libx265'];
        yield 'AV1' => ['libsvtav1'];
    }

    /**
     * One second of 10-bit PQ BT.2020 HEVC in Matroska. x265 writes the metadata as SEI messages, and
     * the second encode, fed frames that carry it, also writes it into the track.
     */
    private function source(): string
    {
        $parameters = sprintf('log-level=error:hdr10=1:master-display=%s:max-cll=1000,400', self::MASTERING_DISPLAY);
        $encode = ['-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', $parameters];
        $first = $this->directory . '/first.mkv';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=s=256x144:r=24:d=1',
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv',
            ...$encode, $first]);
        $source = $this->directory . '/source.mkv';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $first, ...$encode, $source]);
        $track = $this->probe($source, ['-show_streams'])['streams'][0];
        self::assertSame(self::HDR_METADATA, self::hdrMetadata($track['side_data_list'] ?? []), 'The source track carries HDR metadata.');
        self::assertSame(self::HDR_METADATA, $this->elementaryStreamHdrMetadata($source, 'libx265'), 'The source SEI carries HDR metadata.');

        return $source;
    }

    private function libraryProbe(string $source): VideoProbeResult
    {
        $probe = VideoProbeResult::fromProbeOutput(json_decode($this->runMedia(FFprobeArguments::video(VideoSourceInput::file($source))), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($probe->isHdr());

        return $probe;
    }

    private static function encoder(string $codec): SegmentEncoder
    {
        return new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software($codec));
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
     * @return list<string>
     */
    private function elementaryStreamHdrMetadata(string $path, string $codec): array
    {
        $format = self::ELEMENTARY_FORMATS[$codec];
        $elementary = $path . '.' . $format;
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, '-map', '0:v:0', '-c', 'copy', '-f', $format, $elementary]);
        $frames = $this->probe($elementary, ['-f', $format, '-show_frames'])['frames'] ?? [];
        self::assertNotEmpty($frames);

        $sideData = array_merge(...array_map(static fn (array $frame): array => $frame['side_data_list'] ?? [], $frames));

        return self::hdrMetadata($sideData);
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

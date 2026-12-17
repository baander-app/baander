<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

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
 * Streams a generated 10-bit PQ BT.2020 HEVC source that carries HDR10 mastering display and content
 * light metadata through the VAAPI streaming argv on the host's render node: the GPU decodes it, the
 * filter chain downloads the surface, tone-maps it to BT.709 in software and uploads it, and
 * h264_vaapi encodes it. No suite holds it, because the backend runner fails on a skipped test and
 * its containers get no GPU. It runs by hand in the CI or worker image, with the render node and the
 * group that owns it:
 *
 *     docker run --rm --device /dev/dri/renderD128 --group-add "$(stat -c %g /dev/dri/renderD128)" \
 *       -v "$PWD:/var/www/html" -w /var/www/html --entrypoint php IMAGE \
 *       vendor/bin/phpunit tests/Fixtures/Transcode/VaapiToneMapStreamTest.php
 *
 * It skips where the render node is absent or this user cannot open it, and where the node's driver
 * encodes no H.264.
 */
final class VaapiToneMapStreamTest extends TestCase
{
    private const string RENDER_NODE = '/dev/dri/renderD128';

    private const string ENCODER = 'h264_vaapi';

    private const string MASTERING_DISPLAY = 'G(13250,34500)B(7500,3000)R(34000,16000)WP(15635,16450)L(10000000,1)';

    private const array HDR_METADATA = ['Mastering display metadata', 'Content light level metadata'];

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-vaapi-tonemap-' . bin2hex(random_bytes(6));
        if (!is_readable(self::RENDER_NODE) || !is_writable(self::RENDER_NODE)) {
            self::markTestSkipped(self::RENDER_NODE . ' is absent or this user cannot open it.');
        }
        $encode = new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-init_hw_device', 'vaapi=va:' . self::RENDER_NODE, '-filter_hw_device', 'va',
            '-f', 'lavfi', '-i', 'testsrc2=s=256x144:r=24:d=1', '-vf', 'format=nv12,hwupload',
            '-c:v', self::ENCODER, '-f', 'null', '-']);
        $encode->setTimeout(60);
        $encode->run();
        if (!$encode->isSuccessful()) {
            $error = trim($encode->getErrorOutput());
            self::markTestSkipped(sprintf('%s does not encode %s: %s', self::RENDER_NODE, self::ENCODER, $error));
        }
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    #[DataProvider('tiers')]
    public function testAStreamToneMappedToBt709OnTheGpuEncodesWithoutHdrMetadata(?QualityTier $tier): void
    {
        $source = $this->source();
        $probe = $this->libraryProbe($source);
        $tier ??= QualityTier::source($probe->width, $probe->height);
        $profile = EncoderProfile::fromEncoderName(self::ENCODER, self::RENDER_NODE)->withDecoderForSource($probe->videoCodec);
        $encoder = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), $profile);
        $filters = $encoder->buildVideoFilters($probe, $tier);
        self::assertStringContainsString('tonemap=', $filters);

        $published = $this->stream($encoder, $source, $tier, $filters);

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame(['h264', $tier->width, $tier->height], [$stream['codec_name'], $stream['width'], $stream['height']]);
        self::assertSame(['bt709', 'bt709', 'bt709'], [$stream['color_primaries'], $stream['color_transfer'], $stream['color_space']]);
        self::assertSame([], self::hdrMetadata($stream['side_data_list'] ?? []), 'The sample entry carries no HDR metadata.');
        self::assertSame([], $this->elementaryStreamHdrMetadata($published), 'No frame carries HDR metadata.');
    }

    /** @return iterable<string, array{?QualityTier}> */
    public static function tiers(): iterable
    {
        yield 'source frame' => [null];
        yield 'scaled on the GPU' => [QualityTier::p360()];
    }

    /**
     * One second of 10-bit PQ BT.2020 HEVC at 1280x720 in Matroska, which the GPU decodes to P010
     * surfaces. x265 writes the metadata as SEI messages, and the second encode, fed frames that carry
     * it, also writes it into the track.
     */
    private function source(): string
    {
        $parameters = sprintf('log-level=error:hdr10=1:master-display=%s:max-cll=1000,400', self::MASTERING_DISPLAY);
        $encode = ['-pix_fmt', 'yuv420p10le', '-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', $parameters];
        $first = $this->directory . '/first.mkv';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc2=s=1280x720:r=24:d=1',
            '-vf', 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc:range=tv',
            ...$encode, $first]);
        $source = $this->directory . '/source.mkv';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $first, ...$encode, $source]);
        $track = $this->probe($source, ['-show_streams'])['streams'][0];
        self::assertSame(self::HDR_METADATA, self::hdrMetadata($track['side_data_list'] ?? []), 'The source track carries HDR metadata.');

        return $source;
    }

    private function libraryProbe(string $source): VideoProbeResult
    {
        $probe = VideoProbeResult::fromProbeOutput(json_decode($this->runMedia(FFprobeArguments::video(VideoSourceInput::file($source))), true, 512, JSON_THROW_ON_ERROR));
        self::assertTrue($probe->isHdr());
        self::assertSame('yuv420p10le', $probe->pixFmt);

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
     * The HDR metadata that the frames of the file's H.264 bitstream carry, read from the elementary
     * stream alone so that no container metadata reaches the decoder.
     *
     * @return list<string>
     */
    private function elementaryStreamHdrMetadata(string $path): array
    {
        $elementary = $path . '.h264';
        $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y', '-i', $path, '-map', '0:v:0', '-c', 'copy', '-f', 'h264', $elementary]);
        $frames = $this->probe($elementary, ['-f', 'h264', '-show_frames'])['frames'] ?? [];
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

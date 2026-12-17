<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Transcode;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\FFmpegArguments;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Streams generated 10-bit PQ BT.2020 sources that carry HDR10 mastering display and content light
 * metadata through the VAAPI streaming argv on the host's render node: the chain downloads the decoded
 * picture, tone-maps it to BT.709 in software and uploads it, and h264_vaapi encodes it. One source is
 * HEVC Main 10, which the GPU decodes to P010 surfaces. The other is H.264 High 10, which Mesa
 * radeonsi on an RDNA4 GPU does not decode, so there the decoder hands the chain software frames,
 * which the chain uploads before the tone map downloads them again. No suite holds it, because the
 * backend runner fails on a skipped test and its containers get no GPU. It runs by hand in the CI or
 * worker image, with the render node and the group that owns it:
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
    use StreamsHdrSources;

    private const string RENDER_NODE = '/dev/dri/renderD128';

    private const string ENCODER = 'h264_vaapi';

    /** The second encode's codec options for each source codec. */
    private const array SOURCES = [
        'HEVC Main 10' => self::X265_HDR10,
        'H.264 High 10' => ['-pix_fmt', 'yuv420p10le', '-c:v', 'libx264', '-profile:v', 'high10', '-preset', 'ultrafast'],
    ];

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

    #[DataProvider('streams')]
    public function testAStreamToneMappedToBt709OnTheGpuEncodesWithoutHdrMetadata(string $codec, ?QualityTier $tier): void
    {
        $source = $this->source($codec);
        $probe = $this->libraryProbe($source);
        $tier ??= QualityTier::source($probe->width, $probe->height);
        $encoder = self::encoder($probe);
        $filters = $encoder->buildVideoFilters($probe, $tier);
        self::assertStringContainsString('tonemap=', $filters);

        $published = $this->stream($encoder, $source, $tier, $filters);

        $stream = $this->probe($published, ['-show_streams'])['streams'][0];
        self::assertSame(['h264', $tier->width, $tier->height], [$stream['codec_name'], $stream['width'], $stream['height']]);
        self::assertSame(['bt709', 'bt709', 'bt709'], [$stream['color_primaries'], $stream['color_transfer'], $stream['color_space']]);
        self::assertSame([], self::hdrMetadata($stream['side_data_list'] ?? []), 'The sample entry carries no HDR metadata.');
        self::assertSame([], $this->elementaryStreamHdrMetadata($published, 'h264'), 'No frame carries HDR metadata.');
    }

    /** @return iterable<string, array{string, ?QualityTier}> */
    public static function streams(): iterable
    {
        foreach (array_keys(self::SOURCES) as $codec) {
            yield $codec . ' at the source frame' => [$codec, null];
            yield $codec . ' scaled on the GPU' => [$codec, QualityTier::p360()];
        }
    }

    /**
     * The picture the chain's tone map downloads is the source's 10-bit decode bit for bit, and the
     * picture it uploads is the software encode's, repacked as NV12, whether the GPU decoded the source
     * or handed the chain software frames.
     */
    #[DataProvider('sources')]
    public function testTheToneMapTakesTheDecodedPictureAtFullDepthAndUploadsTheSoftwareEncodesPicture(string $codec): void
    {
        $source = $this->source($codec);
        $probe = $this->libraryProbe($source);
        self::assertSame('yuv420p10le', $probe->pixFmt);
        $tier = QualityTier::source($probe->width, $probe->height);
        $filters = self::encoder($probe)->buildVideoFilters($probe, $tier);
        $download = strstr($filters, ',zscale=', true);
        self::assertIsString($download, 'The chain tone-maps in software.');
        self::assertStringEndsWith(',hwupload', $filters, 'The chain uploads the tone-mapped picture last.');
        $software = new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), EncoderProfile::software('libx264'))
            ->buildVideoFilters($probe, $tier);

        $device = ['-init_hw_device', 'vaapi=' . self::RENDER_NODE . ':' . self::RENDER_NODE, '-filter_hw_device', self::RENDER_NODE,
            ...FFmpegArguments::input(self::profile($probe))];
        self::assertSame($this->pictureHash($source, [], 'format=p010le'), $this->pictureHash($source, $device, $download));
        self::assertSame(
            $this->pictureHash($source, [], $software . ',format=nv12'),
            $this->pictureHash($source, $device, substr($filters, 0, -strlen(',hwupload'))),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function sources(): iterable
    {
        foreach (array_keys(self::SOURCES) as $codec) {
            yield $codec => [$codec];
        }
    }

    /** One second of the codec's 10-bit PQ BT.2020 video at 1280x720. */
    private function source(string $codec): string
    {
        return $this->hdrSource('1280x720', self::SOURCES[$codec]);
    }

    /**
     * The MD5 of every decoded and filtered frame.
     *
     * @param list<string> $input the options before the input
     */
    private function pictureHash(string $source, array $input, string $filters): string
    {
        return $this->runMedia(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', ...$input,
            '-i', $source, '-vf', $filters, '-f', 'md5', '-']);
    }

    private static function encoder(VideoProbeResult $probe): SegmentEncoder
    {
        return new SegmentEncoder(new MediaExecutionPolicy(new DeploymentProfile()), self::profile($probe));
    }

    private static function profile(VideoProbeResult $probe): EncoderProfile
    {
        return EncoderProfile::fromEncoderName(self::ENCODER, self::RENDER_NODE)->withDecoderForSource($probe->videoCodec);
    }
}

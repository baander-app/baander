<?php

declare(strict_types=1);

namespace Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\SourceFrame;
use App\Transcode\Domain\ValueObject\SubtitleBurnIn;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\SegmentEncoder;
use App\Transcode\Infrastructure\FFmpeg\VideoSourceInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The VAAPI filter chain takes software frames as well as decoded surfaces, and keeps the display shape
 * of a frame it scales into another shape. FFmpeg 8.1 with Mesa radeonsi on an RDNA4 GPU decodes no
 * MPEG-2, so a DVD title reaches the chain as software frames.
 */
final class SegmentEncoderVaapiChainTest extends TestCase
{
    private const string DEVICE = '/dev/dri/renderD128';

    /** @return iterable<string, array{string}> */
    public static function vaapiEncoders(): iterable
    {
        yield 'hevc_vaapi' => ['hevc_vaapi'];
        yield 'h264_vaapi' => ['h264_vaapi'];
    }

    #[DataProvider('vaapiEncoders')]
    public function testASourceQualityChainOnlyUploadsTheFrame(string $encoder): void
    {
        self::assertSame(
            'format=nv12|vaapi,hwupload',
            $this->vaapi($encoder)->buildVideoFilters(self::probe(720, 480), QualityTier::source(720, 480)),
        );
        self::assertSame(
            'format=nv12|vaapi,hwupload',
            $this->vaapi($encoder)->buildVideoFilters(self::probe(1920, 1080), QualityTier::source(1920, 1080)),
        );
    }

    public function testATierChainLeadsWithTheUploadAndScalesOnTheDevice(): void
    {
        self::assertSame(
            'format=nv12|vaapi,hwupload,scale_vaapi=1280:720',
            $this->vaapi()->buildVideoFilters(self::probe(1920, 1080), QualityTier::p720()),
            'a 16:9 frame scaled to a 16:9 tier keeps its shape and needs no new ratio',
        );
        self::assertSame(
            'format=nv12|vaapi,hwupload,deinterlace_vaapi,scale_vaapi=1280:720,setsar=r=sar:max=10000',
            $this->vaapi()->buildVideoFilters(self::probe(720, 480, interlaced: true), QualityTier::p720()),
        );
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function uploadFormats(): iterable
    {
        yield 'a 10-bit PQ source, tone-mapped' => ['yuv420p10le', 'smpte2084', 'format=p010le|vaapi,hwupload,hwdownload,format=p010le,'];
        yield 'a 10-bit HLG source, tone-mapped' => ['yuv420p10le', 'arib-std-b67', 'format=p010le|vaapi,hwupload,hwdownload,format=p010le,'];
        yield 'an 8-bit PQ source, tone-mapped' => ['yuv420p', 'smpte2084', 'format=nv12|vaapi,hwupload,hwdownload,format=nv12,'];
        yield 'a 10-bit SDR source' => ['yuv420p10le', null, 'format=nv12|vaapi,hwupload,scale_vaapi=1280:720'];
    }

    /**
     * A software frame is uploaded in the format the tone map downloads, so a 10-bit picture reaches the
     * tone map at full depth; without a tone map it is uploaded as NV12.
     */
    #[DataProvider('uploadFormats')]
    public function testASoftwareFrameIsUploadedInTheFormatTheToneMapDownloads(string $pixelFormat, ?string $transfer, string $lead): void
    {
        $stream = ['codec_type' => 'video', 'width' => 1920, 'height' => 1080, 'pix_fmt' => $pixelFormat];
        if ($transfer !== null) {
            $stream += ['color_primaries' => 'bt2020', 'color_transfer' => $transfer, 'color_space' => 'bt2020nc'];
        }

        $filters = $this->vaapi()->buildVideoFilters(VideoProbeResult::fromProbeOutput(['streams' => [$stream]]), QualityTier::p720());

        self::assertStringStartsWith($lead, $filters);
    }

    /** @return iterable<string, array{int, int, QualityTier}> */
    public static function framesThatChangeShape(): iterable
    {
        yield 'a DVD frame into a 16:9 tier' => [720, 480, QualityTier::p720()];
        yield 'a PAL DVD frame into a 16:9 tier' => [720, 576, QualityTier::p480()];
        yield 'an odd source frame rounded down to even' => [1919, 1080, QualityTier::source(1919, 1080)];
    }

    #[DataProvider('framesThatChangeShape')]
    public function testAFrameScaledIntoAnotherShapeIsStampedWithTheRatioThatKeepsItsDisplayShape(int $width, int $height, QualityTier $tier): void
    {
        $filters = $this->vaapi()->buildVideoFilters(self::probe($width, $height), $tier);

        self::assertStringStartsWith('format=nv12|vaapi,hwupload,', $filters);
        self::assertStringContainsString(sprintf('scale_vaapi=%d:%d', $tier->width, $tier->height), $filters);
        self::assertStringEndsWith(',setsar=r=sar:max=10000', $filters);
    }

    public function testSoftwareAndOtherHardwareChainsAreUnchanged(): void
    {
        $software = $this->encoder(EncoderProfile::software('libx264'));
        self::assertSame('scale=1280:720:flags=fast_bilinear', $software->buildVideoFilters(self::probe(720, 480), QualityTier::p720()));
        self::assertSame('', $software->buildVideoFilters(self::probe(720, 480), QualityTier::source(720, 480)));
        $nvenc = $this->encoder(EncoderProfile::fromEncoderName('hevc_nvenc'));
        self::assertSame('scale_cuda=1280:720', $nvenc->buildVideoFilters(self::probe(720, 480), QualityTier::p720()));
        self::assertSame('', $nvenc->buildVideoFilters(self::probe(1920, 1080), QualityTier::source(1920, 1080)));
    }

    #[DataProvider('vaapiEncoders')]
    public function testTheUploadDeviceExistsBeforeTheInputsAndIsTheOneTheDecoderNames(string $encoder): void
    {
        $args = $this->vaapi($encoder)->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), 'format=nv12|vaapi,hwupload', '/output');

        $init = array_search('-init_hw_device', $args, true);
        self::assertIsInt($init);
        self::assertSame(['-init_hw_device', 'vaapi=' . self::DEVICE . ':' . self::DEVICE, '-filter_hw_device', self::DEVICE], array_slice($args, $init, 4));
        self::assertLessThan(array_search('-i', $args, true), $init);
        self::assertLessThan(array_search('-hwaccel', $args, true), $init);
        self::assertSame(self::DEVICE, $args[array_search('-hwaccel_device', $args, true) + 1], 'the decoder finds the device by its name');
        self::assertCount(1, array_keys($args, '-init_hw_device', true));
    }

    public function testAProfileWithoutADeviceInitialisesTheDefaultOne(): void
    {
        $profile = new EncoderProfile(HardwareAccelerator::Vaapi, 'hevc_vaapi', '', 'vaapi', '', 'vaapi');
        $args = $this->encoder($profile)->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output');

        $init = array_search('-init_hw_device', $args, true);
        self::assertIsInt($init);
        self::assertSame(['-init_hw_device', 'vaapi=vaapi', '-filter_hw_device', 'vaapi'], array_slice($args, $init, 4));
        self::assertNotContains('-hwaccel_device', $args);
    }

    public function testSoftwareEncodesAndSubtitleBurnInInitialiseNoDevice(): void
    {
        $software = $this->encoder(EncoderProfile::software('libx264'))
            ->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output');
        $burnIn = $this->vaapi()->buildStreamArgs(VideoSourceInput::file('/source.mkv'), QualityTier::p720(), '', '/output',
            subtitleBurnIn: new SubtitleBurnIn('/subtitles/source.ass'));

        self::assertNotContains('-init_hw_device', $software);
        self::assertNotContains('-init_hw_device', $burnIn, 'a burn-in encodes in software');
        self::assertNotContains('-filter_hw_device', $burnIn);
    }

    public function testATurnedSourceIsDecodedIntoMemoryAndUploaded(): void
    {
        $turned = $this->vaapi()->forSource(burnsSubtitles: false, turned: true);
        $args = $this->vaapi()->buildStreamArgs(VideoSourceInput::file('/source.mov'), QualityTier::p720(), '', '/output', sourceFrame: new SourceFrame(1080, 1920, turned: true));

        self::assertStringStartsWith('format=nv12|vaapi,hwupload,', $turned->buildVideoFilters(self::probe(1080, 1920), QualityTier::p720()));
        self::assertNotContains('-hwaccel', $args);
        self::assertNotContains('-hwaccel_output_format', $args);
        self::assertContains('-filter_hw_device', $args, 'the upload still needs the device');
        self::assertContains('hevc_vaapi', $args);
    }

    /** @return iterable<string, array{string, string}> */
    public static function encodersOfATurnedSource(): iterable
    {
        yield 'software' => ['libx265', 'libx265'];
        yield 'VAAPI' => ['h264_vaapi', 'h264_vaapi'];
        yield 'VideoToolbox, which decodes into memory' => ['hevc_videotoolbox', 'hevc_videotoolbox'];
        yield 'NVENC' => ['hevc_nvenc', 'libx264'];
        yield 'Quick Sync' => ['hevc_qsv', 'libx264'];
        yield 'AMF' => ['hevc_amf', 'libx264'];
    }

    #[DataProvider('encodersOfATurnedSource')]
    public function testOnlyADeviceWhoseFiltersTakeFramesFromMemoryEncodesATurnedSource(string $encoder, string $chosen): void
    {
        $encoder = $this->encoder(EncoderProfile::fromEncoderName($encoder));

        self::assertSame($chosen, $encoder->forSource(burnsSubtitles: false, turned: true)->getEncoderProfile()->encoder);
        self::assertSame($encoder, $encoder->forSource(burnsSubtitles: false, turned: false));
    }

    private function vaapi(string $encoder = 'hevc_vaapi'): SegmentEncoder
    {
        return $this->encoder(EncoderProfile::fromEncoderName($encoder, self::DEVICE));
    }

    private function encoder(EncoderProfile $profile): SegmentEncoder
    {
        return new SegmentEncoder(
            new MediaExecutionPolicy(new DeploymentProfile()),
            $profile,
        );
    }

    private static function probe(int $width, int $height, bool $interlaced = false): VideoProbeResult
    {
        $stream = ['codec_type' => 'video', 'width' => $width, 'height' => $height];
        if ($interlaced) {
            $stream['field_order'] = 'tt';
        }

        return VideoProbeResult::fromProbeOutput(['streams' => [$stream]]);
    }
}

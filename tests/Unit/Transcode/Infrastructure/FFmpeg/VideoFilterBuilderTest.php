<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg;

use App\Transcode\Domain\Service\VideoProcessingRules;
use App\Transcode\Domain\ValueObject\ColorSpace;
use App\Transcode\Domain\ValueObject\HardwareAccelerator;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\ToneMapMethod;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use App\Transcode\Infrastructure\FFmpeg\VideoFilterBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoFilterBuilderTest extends TestCase
{
    public function testEmptyBuilderReturnsEmptyString(): void
    {
        $builder = VideoFilterBuilder::create();

        $this->assertSame('', $builder->build());
        $this->assertSame([], $builder->getFilters());
    }

    public function testScaleAddsFilter(): void
    {
        $tier = QualityTier::p720();
        $filter = VideoFilterBuilder::create()->scale($tier)->build();

        $this->assertStringContainsString('scale=1280:720', $filter);
    }

    public function testDeinterlaceAddsFilter(): void
    {
        $filter = VideoFilterBuilder::create()->deinterlace()->build();

        $this->assertStringContainsString('yadif', $filter);
    }

    public function testFramerateAddsFilter(): void
    {
        $filter = VideoFilterBuilder::create()->framerate(30.0)->build();

        $this->assertStringContainsString('fps=30.000', $filter);
    }

    public function testFramerateZeroSkipsFilter(): void
    {
        $filter = VideoFilterBuilder::create()->framerate(0.0)->build();

        $this->assertStringNotContainsString('fps', $filter);
    }

    #[DataProvider('sdrColorSpaces')]
    public function testTonemapSkipsForSdrContent(ColorSpace $colorSpace): void
    {
        $probe = new VideoProbeResult(
            duration: 100.0,
            width: 1920,
            height: 1080,
            framerate: 24.0,
            colorSpace: $colorSpace,
            colorRange: 'tv',
            pixFmt: 'yuv420p',
            videoBitrate: 5_000_000,
            videoCodec: 'h264',
            audioChannels: 2,
            audioCodec: 'aac',
            audioSampleRate: 48_000,
            isInterlaced: false,
        );

        $filter = VideoFilterBuilder::create()->tonemap($probe, ToneMapMethod::Hable)->build();

        self::assertSame(ToneMapMethod::None, VideoProcessingRules::resolveToneMapMethod($probe, QualityTier::p720()));
        self::assertSame('', $filter);
    }

    /** @return iterable<string, array{ColorSpace}> */
    public static function sdrColorSpaces(): iterable
    {
        yield 'BT.709' => [ColorSpace::bt709()];
        foreach (['bt709', 'bt2020-10', 'bt2020-12', 'unknown', ''] as $transfer) {
            yield 'BT.2020 ' . ($transfer === '' ? 'empty' : $transfer) => [new ColorSpace('bt2020', $transfer, 'bt2020nc')];
        }
    }

    public function testTonemapAddsFiltersForHdrContent(): void
    {
        $probe = new VideoProbeResult(
            duration: 100.0,
            width: 3840,
            height: 2160,
            framerate: 24.0,
            colorSpace: new ColorSpace('bt2020', 'smpte2084', 'bt2020nc'),
            colorRange: 'tv',
            pixFmt: 'yuv420p10le',
            videoBitrate: 20_000_000,
            videoCodec: 'hevc',
            audioChannels: 6,
            audioCodec: 'truehd',
            audioSampleRate: 48_000,
            isInterlaced: false,
        );

        $filter = VideoFilterBuilder::create()->tonemap($probe, ToneMapMethod::Hable)->build();

        $this->assertStringContainsString('zscale', $filter);
        $this->assertStringContainsString('tonemap', $filter);
        $this->assertStringContainsString('tonemap=hable', $filter);
    }

    public function testCombinedFiltersAreChained(): void
    {
        $tier = QualityTier::p720();
        $probe = new VideoProbeResult(
            duration: 100.0,
            width: 1920,
            height: 1080,
            framerate: 29.97,
            colorSpace: new ColorSpace('bt709', 'bt709', 'bt709'),
            colorRange: 'tv',
            pixFmt: 'yuv420p',
            videoBitrate: 5_000_000,
            videoCodec: 'h264',
            audioChannels: 2,
            audioCodec: 'aac',
            audioSampleRate: 48_000,
            isInterlaced: true,
        );

        $filter = VideoFilterBuilder::create()
            ->deinterlace()
            ->tonemap($probe, ToneMapMethod::Hable)
            ->scale($tier)
            ->framerate(30.0)
            ->build();

        $this->assertStringContainsString('yadif', $filter);
        $this->assertStringContainsString('scale=1280:720', $filter);
        $this->assertStringContainsString('fps=30.000', $filter);
    }

    //
    // Hardware acceleration tests
    //

    public function testHardwareScaleNvenc(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Nvenc);
        $builder->scale(QualityTier::p1080());
        $this->assertSame('scale_cuda=1920:1080', $builder->build());
    }

    public function testHardwareScaleVaapi(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Vaapi);
        $builder->scale(QualityTier::p1080());
        $this->assertSame('scale_vaapi=1920:1080', $builder->build());
    }

    public function testHardwareScaleQsv(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Qsv);
        $builder->scale(QualityTier::p1080());
        $this->assertSame('scale_qsv=1920:1080', $builder->build());
    }

    public function testHardwareDeinterlaceNvenc(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Nvenc);
        $builder->deinterlace();
        $this->assertSame('yadif_cuda', $builder->build());
    }

    public function testHardwareDeinterlaceVaapi(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Vaapi);
        $builder->deinterlace();
        $this->assertSame('deinterlace_vaapi', $builder->build());
    }

    public function testNvencTonemapUsesHybridSoftwareChain(): void
    {
        $probe = $this->createHdrProbe();
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Nvenc);
        $builder->tonemap($probe, ToneMapMethod::Hable);

        $this->assertSame(
            'hwdownload,format=p010le,'
            . 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc,zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv,format=yuv420p,'
            . 'hwupload_cuda',
            $builder->build(),
        );
    }

    public function testNvencSdrFilterIsUnchanged(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Nvenc);
        $builder->deinterlace();
        $builder->tonemap($this->createHdrProbe(ColorSpace::bt709(), 'yuv420p'), ToneMapMethod::Hable);
        $builder->scale(QualityTier::p720());

        $this->assertSame('yadif_cuda,scale_cuda=1280:720', $builder->build());
    }

    public function testNonNvencTonemapStringsArePinned(): void
    {
        $toneMap = 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc,zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv';
        $expected = [
            'none' => $toneMap . ',format=yuv420p',
            'vaapi' => 'hwdownload,format=p010le,' . $toneMap . ',format=yuv420p,format=nv12,hwupload',
            'qsv' => 'hwdownload,format=p010le,' . $toneMap . ',format=yuv420p,format=nv12,hwupload',
            'amf' => 'hwdownload,format=p010le,' . $toneMap . ',format=yuv420p,format=nv12,hwupload',
            'videotoolbox' => $toneMap . ',format=yuv420p',
        ];

        foreach ($expected as $accelerator => $string) {
            $builder = VideoFilterBuilder::create(HardwareAccelerator::from($accelerator));
            $builder->tonemap($this->createHdrProbe(), ToneMapMethod::Hable);
            $this->assertSame($string, $builder->build(), $accelerator);
        }
    }

    /** @return iterable<string, array{HardwareAccelerator}> */
    public static function downloadingAccelerators(): iterable
    {
        foreach ([HardwareAccelerator::Nvenc, HardwareAccelerator::Vaapi, HardwareAccelerator::Qsv, HardwareAccelerator::Amf] as $accelerator) {
            yield $accelerator->value => [$accelerator];
        }
    }

    #[DataProvider('downloadingAccelerators')]
    public function testAToneMapDownloadsTheSurfaceInTheFormatItsDecoderHoldsTheSource(HardwareAccelerator $accelerator): void
    {
        $download = fn (string $pixFmt): string => VideoFilterBuilder::create($accelerator)
            ->tonemap($this->createHdrProbe(pixFmt: $pixFmt), ToneMapMethod::Hable)
            ->getFilters()[0];

        self::assertSame('hwdownload,format=p010le', $download('yuv420p10le'));
        self::assertSame('hwdownload,format=nv12', $download('yuv420p'));
        self::assertSame('hwdownload,format=nv12', $download('yuvj420p'));
    }

    public function testATonemapThatDeletesHdrMetadataDeletesItAfterTheSoftwareToneMapBeforeAnyUpload(): void
    {
        $toneMap = 'setparams=color_primaries=bt2020:color_trc=smpte2084:colorspace=bt2020nc,zscale=t=linear:npl=100,format=gbrpf32le,zscale=p=bt709,tonemap=tonemap=hable:desat=0,zscale=t=bt709:m=bt709:r=tv';
        $deletion = 'sidedata=mode=delete:type=MASTERING_DISPLAY_METADATA,sidedata=mode=delete:type=CONTENT_LIGHT_LEVEL';
        $yuv420p = $toneMap . ',format=yuv420p,' . $deletion;
        $nv12 = 'hwdownload,format=p010le,' . $toneMap . ',format=yuv420p,format=nv12,' . $deletion . ',hwupload';
        $expected = [
            'none' => $yuv420p,
            'nvenc' => 'hwdownload,format=p010le,' . $yuv420p . ',hwupload_cuda',
            'vaapi' => $nv12,
            'qsv' => $nv12,
            'amf' => $nv12,
            'videotoolbox' => $yuv420p,
        ];

        foreach ($expected as $accelerator => $string) {
            $builder = VideoFilterBuilder::create(HardwareAccelerator::from($accelerator));
            $builder->tonemap($this->createHdrProbe(), ToneMapMethod::Hable, deletesHdrMetadata: true);
            $this->assertSame($string, $builder->build(), $accelerator);
        }
    }

    public function testAnHdrPictureKeptWithoutATonemapKeepsItsHdrMetadata(): void
    {
        $builder = VideoFilterBuilder::create()->tonemap($this->createHdrProbe(), ToneMapMethod::None, deletesHdrMetadata: true);

        $this->assertSame('', $builder->build());
    }

    public function testVaapiTonemapUsesHybridMode(): void
    {
        $probe = $this->createHdrProbe();
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Vaapi);
        $builder->tonemap($probe, ToneMapMethod::Hable);
        $result = $builder->build();
        $this->assertStringContainsString('hwdownload', $result);
        $this->assertStringContainsString('hwupload', $result);
        $this->assertStringContainsString('zscale', $result);
    }

    public function testSoftwareTonemapUnchangedWithHardwareNone(): void
    {
        $probe = $this->createHdrProbe();
        $builderNone = VideoFilterBuilder::create(HardwareAccelerator::None);
        $builderNone->tonemap($probe, ToneMapMethod::Hable);
        $defaultBuilder = VideoFilterBuilder::create();
        $defaultBuilder->tonemap($probe, ToneMapMethod::Hable);
        $this->assertSame($builderNone->build(), $defaultBuilder->build());
    }

    public function testAppendHwuploadSkipsForNone(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::None);
        $builder->scale(QualityTier::p720());
        $builder->appendHwupload();
        $this->assertStringNotContainsString('hwupload', $builder->build());
    }

    public function testAppendHwuploadAddsForNvenc(): void
    {
        $builder = VideoFilterBuilder::create(HardwareAccelerator::Nvenc);
        $builder->scale(QualityTier::p720());
        $builder->appendHwupload();
        $this->assertStringContainsString('hwupload', $builder->build());
    }

    private function createHdrProbe(?ColorSpace $colorSpace = null, string $pixFmt = 'yuv420p10le'): VideoProbeResult
    {
        return new VideoProbeResult(
            duration: 120.0,
            width: 3840,
            height: 2160,
            framerate: 24.0,
            colorSpace: $colorSpace ?? ColorSpace::bt2020Pq(),
            colorRange: null,
            pixFmt: $pixFmt,
            videoBitrate: 20_000_000,
            videoCodec: 'hevc',
            audioChannels: 6,
            audioCodec: 'eac3',
            audioSampleRate: 48_000,
            isInterlaced: false,
        );
    }
}

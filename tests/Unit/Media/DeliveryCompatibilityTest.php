<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Media\Application\DTO\DeliveryDestination;
use App\Media\Application\DTO\DeliveryKind;
use App\Media\Application\DTO\DeliverySource;
use App\Media\Application\Service\DeliveryCompatibility;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use PHPUnit\Framework\TestCase;

final class DeliveryCompatibilityTest extends TestCase
{
    public function testOriginalRequiresActualSourceCodecsAndContainer(): void
    {
        $decision = $this->service()->decide($this->source(), new DeliveryDestination(['mp4'], ['h264'], ['aac']));
        self::assertSame(DeliveryKind::Original, $decision->kind);
    }

    public function testContainerMismatchSelectsCopyWithAbsoluteIndices(): void
    {
        $decision = $this->service()->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']));
        self::assertSame(DeliveryKind::Copy, $decision->kind);
        self::assertNotNull($decision->selection);
        self::assertSame(4, $decision->selection->videoStreamIndex);
        self::assertSame(7, $decision->selection->audioStreamIndex);
        self::assertNull($decision->url);
    }

    public function testReceiverClaimsCannotPermitAnUnsupportedCodec(): void
    {
        $decision = $this->service()->decide($this->source(), new DeliveryDestination(['mp4'], ['hevc'], ['aac']));
        self::assertSame(DeliveryKind::Incompatible, $decision->kind);
        self::assertSame('video_codec_unsupported', $decision->reason);
    }

    public function testBurnInAndChannelReductionRequireEncoding(): void
    {
        $source = $this->source();
        self::assertSame('subtitle_burn_in_required', $this->service()->decide($source, new DeliveryDestination(['mp4'], ['h264'], ['aac'], subtitleBurnIn: true))->reason);
        self::assertSame('audio_channels_unsupported', $this->service()->decide($source, new DeliveryDestination(['mp4'], ['h264'], ['aac'], maxAudioChannels: 1))->reason);
        self::assertSame(DeliveryKind::Encoded, $this->service(new DeploymentProfile())->decide($source, new DeliveryDestination(['mp4'], ['hevc'], ['aac']))->kind);
    }

    public function testUntrustedStreamIndexCannotBecomeCopySelection(): void
    {
        $source = new DeliverySource('matroska', 'h264', null, 'aac', 7, 2, 1920, 1080, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p');
        self::assertSame('source_stream_metadata_unavailable', $this->service()->decide($source, new DeliveryDestination(['mp4'], ['h264'], ['aac']))->reason);
    }

    public function testFileContainerSupportDoesNotImplyAdaptiveSupport(): void
    {
        $decision = $this->service()->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac']));
        self::assertSame(DeliveryKind::Incompatible, $decision->kind);
        self::assertSame('container_unsupported', $decision->reason);
    }

    public function testHighBitDepthAndHdrRequireDeclaredReceiverSupport(): void
    {
        $source = new DeliverySource('mp4', 'hevc', 0, 'aac', 1, 2, 1920, 1080, bitDepth: 10, hdr: true, pixelFormat: 'yuv420p10le');
        self::assertSame('video_bit_depth_unsupported', $this->service()->decide($source, new DeliveryDestination(['mp4'], ['hevc'], ['aac'], pixelFormats: ['yuv420p10le']))->reason);
        self::assertSame('video_hdr_unsupported', $this->service()->decide($source, new DeliveryDestination(['mp4'], ['hevc'], ['aac'], maxBitDepth: 10, pixelFormats: ['yuv420p10le']))->reason);
        self::assertSame(DeliveryKind::Original, $this->service()->decide($source, new DeliveryDestination(['mp4'], ['hevc'], ['aac'], maxBitDepth: 10, supportsHdr: true, pixelFormats: ['yuv420p10le']))->kind);
    }

    public function testZeroAudioSlotsRefuseAudioCopyWithTheCompatibilityExplanation(): void
    {
        $service = new DeliveryCompatibility(new MediaExecutionPolicy(new DeploymentProfile(videoEncoderSlots: 2, audioEncoderSlots: 0)));
        $audio = new DeliverySource('matroska', null, null, 'aac', 1, 2, video: false);

        $refused = $service->decide($audio, new DeliveryDestination(['mp4'], [], ['aac'], transports: ['file']));
        self::assertSame(DeliveryKind::Incompatible, $refused->kind);
        self::assertSame('container_unsupported', $refused->reason);
        self::assertSame(DeliveryKind::Copy, $service->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']))->kind);
    }

    public function testZeroVideoSlotsRefuseVideoCopyWhileAudioCopyContinues(): void
    {
        $service = new DeliveryCompatibility(new MediaExecutionPolicy(new DeploymentProfile(videoEncoderSlots: 0, audioEncoderSlots: 1)));

        $refused = $service->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']));
        self::assertSame(DeliveryKind::Incompatible, $refused->kind);
        self::assertSame('container_unsupported', $refused->reason);
        $audio = new DeliverySource('matroska', null, null, 'aac', 1, 2, video: false);
        self::assertSame(DeliveryKind::Copy, $service->decide($audio, new DeliveryDestination(['mp4'], [], ['aac'], transports: ['file']))->kind);
    }

    public function testRemuxSharedCopyPoolKeepsBothCopies(): void
    {
        $audio = new DeliverySource('matroska', null, null, 'aac', 1, 2, video: false);

        self::assertSame(DeliveryKind::Copy, $this->service()->decide($audio, new DeliveryDestination(['mp4'], [], ['aac'], transports: ['file']))->kind);
        self::assertSame(DeliveryKind::Copy, $this->service()->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']))->kind);
    }

    public function testManualQualityEncodesTheRequestedResolutionInsteadOfReturningTheOriginal(): void
    {
        $decision = $this->service(new DeploymentProfile())->decide(
            $this->source(),
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: '480p'),
        );

        self::assertSame(DeliveryKind::Encoded, $decision->kind);
        self::assertSame('requested_quality_requires_encoding', $decision->reason);
    }

    public function testManualQualityAllowsTheExactSourceHeightWithoutEncoding(): void
    {
        $decision = $this->service()->decide(
            $this->source(),
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: '1080p'),
        );

        self::assertSame(DeliveryKind::Original, $decision->kind);
    }

    public function testManualQualityRejectsUpscalingAndDestinationLimits(): void
    {
        foreach ([
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: '1440p'),
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], maxHeight: 360, qualityTier: '720p'),
        ] as $destination) {
            $decision = $this->service(new DeploymentProfile())->decide($this->source(), $destination);
            self::assertSame(DeliveryKind::Incompatible, $decision->kind);
            self::assertSame('requested_quality_unavailable', $decision->reason);
        }
    }

    public function testManualQualityRequiresKnownDimensionsAndSufficientSourceWidth(): void
    {
        foreach ([null, 1000] as $width) {
            $source = new DeliverySource(
                'mp4',
                'h264',
                4,
                'aac',
                7,
                2,
                $width,
                1080,
                bitDepth: 8,
                hdr: false,
                pixelFormat: 'yuv420p',
            );
            $decision = $this->service(new DeploymentProfile())->decide(
                $source,
                new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: '1080p'),
            );
            self::assertSame(DeliveryKind::Incompatible, $decision->kind);
        }
    }

    public function testManualQualityAdmitsADiscTitleAtTheHeightOfItsFrame(): void
    {
        $title = new DeliverySource('dvdvideo', 'mpeg2video', 0, 'ac3', 1, 6, 720, 480, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Dvd, 1));
        $service = $this->service(new DeploymentProfile());

        $admitted = $service->decide($title, new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: '480p'));
        self::assertSame(DeliveryKind::Encoded, $admitted->kind);
        $refused = $service->decide($title, new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: '720p'));
        self::assertSame(DeliveryKind::Incompatible, $refused->kind);
        self::assertSame('requested_quality_unavailable', $refused->reason);
    }

    public function testManualQualityRefusesATierWiderThanAPortraitSource(): void
    {
        $portrait = new DeliverySource('mp4', 'h264', 0, 'aac', 1, 2, 1080, 1920, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p');
        $service = $this->service(new DeploymentProfile());

        self::assertSame(DeliveryKind::Encoded, $service->decide($portrait, new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: '480p'))->kind);
        $refused = $service->decide($portrait, new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: '720p'));
        self::assertSame(DeliveryKind::Incompatible, $refused->kind);
        self::assertSame('requested_quality_unavailable', $refused->reason);
    }

    public function testADiscTitleIsEncodedEvenWhenItsStreamsCouldBeDeliveredOrCopied(): void
    {
        $title = new DeliverySource('mp4', 'h264', 4, 'aac', 7, 2, 1920, 1080, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Bluray, 800));
        $encoding = $this->service(new DeploymentProfile());

        foreach ([
            new DeliveryDestination(['mp4'], ['h264'], ['aac']),
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']),
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: '1080p'),
        ] as $destination) {
            $decision = $encoding->decide($title, $destination);
            self::assertSame(DeliveryKind::Encoded, $decision->kind);
            self::assertSame('disc_title_requires_encoding', $decision->reason);
        }
        self::assertSame(DeliveryKind::Original, $encoding->decide($this->source(), new DeliveryDestination(['mp4'], ['h264'], ['aac']))->kind);
    }

    public function testADiscTitleIsIncompatibleWhereOnlyCopiesRun(): void
    {
        $title = new DeliverySource(null, 'h264', 4, 'aac', 7, 2, 1920, 1080, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Bluray, 800));

        $decision = $this->service()->decide($title, new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']));

        self::assertSame(DeliveryKind::Incompatible, $decision->kind);
        self::assertSame('disc_title_requires_encoding', $decision->reason);
        self::assertSame(DeliveryKind::Copy, $this->service()->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']))->kind);
    }

    public function testTheSourceQualityTakesTheOriginalThenACopyThenAnEncodeAtTheSourceFrame(): void
    {
        $encoding = $this->service(new DeploymentProfile());
        $source = static fn(array $transports = ['file'], array $codecs = ['h264']): DeliveryDestination
            => new DeliveryDestination(['mp4'], $codecs, ['aac'], transports: $transports, qualityTier: 'source');

        self::assertSame(DeliveryKind::Original, $encoding->decide($this->source(), $source())->kind);
        self::assertSame(DeliveryKind::Copy, $encoding->decide($this->source('matroska'), $source(['hls']))->kind);
        $encoded = $encoding->decide($this->source(), $source(['hls'], ['hevc']));
        self::assertSame(DeliveryKind::Encoded, $encoded->kind);
        self::assertSame('video_codec_unsupported', $encoded->reason);
        $small = new DeliverySource('mp4', 'h264', 4, 'aac', 7, 2, 320, 240, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p');
        self::assertSame(DeliveryKind::Original, $encoding->decide($small, $source())->kind, 'a frame below every tier keeps its own quality');
    }

    public function testTheSourceQualityOnAServerWithoutVideoEncodingIsOnlyTheOriginalOrACopy(): void
    {
        $remux = $this->service();

        self::assertSame(DeliveryKind::Original, $remux->decide($this->source(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: 'source'))->kind);
        self::assertSame(DeliveryKind::Copy, $remux->decide($this->source('matroska'), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: 'source'))->kind);
        $refused = $remux->decide($this->source(), new DeliveryDestination(['mp4'], ['hevc'], ['aac'], transports: ['hls'], qualityTier: 'source'));
        self::assertSame(DeliveryKind::Incompatible, $refused->kind);
        self::assertSame('video_codec_unsupported', $refused->reason);
    }

    public function testTheSourceQualityNeverScalesToADestinationSmallerThanTheSource(): void
    {
        foreach ([
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], maxHeight: 720, qualityTier: 'source'),
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], maxWidth: 1280, qualityTier: 'source'),
        ] as $destination) {
            $decision = $this->service(new DeploymentProfile())->decide($this->source(), $destination);
            self::assertSame(DeliveryKind::Incompatible, $decision->kind);
            self::assertSame('requested_quality_unavailable', $decision->reason);
        }
        $unknown = new DeliverySource('mp4', 'h264', 4, 'aac', 7, 2, null, null, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p');
        self::assertSame('requested_quality_unavailable', $this->service()->decide($unknown, new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: 'source'))->reason);
    }

    public function testADiscTitleAtTheSourceQualityIsEncodedOrRefusedWhereOnlyCopiesRun(): void
    {
        $title = new DeliverySource('dvdvideo', 'mpeg2video', 0, 'ac3', 1, 6, 720, 480, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Dvd, 1));
        $destination = new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: 'source');

        $encoded = $this->service(new DeploymentProfile())->decide($title, $destination);
        self::assertSame(DeliveryKind::Encoded, $encoded->kind);
        self::assertSame(DeliveryKind::Incompatible, $this->service()->decide($title, $destination)->kind);
    }

    private function service(?DeploymentProfile $profile = null): DeliveryCompatibility
    {
        return new DeliveryCompatibility(new MediaExecutionPolicy($profile ?? new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2)));
    }

    private function source(string $container = 'mp4'): DeliverySource
    {
        return new DeliverySource($container, 'h264', 4, 'aac', 7, 2, 1920, 1080, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p');
    }
}

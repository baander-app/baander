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
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testAVvcFileCopiesIntoMp4OverAdaptiveStreaming(): void
    {
        $source = new DeliverySource('matroska', 'vvc', 4, 'aac', 7, 2, 1920, 1080, bitDepth: 10, hdr: false, pixelFormat: 'yuv420p10le');
        $decision = $this->service()->decide($source, new DeliveryDestination(
            ['mp4'], ['vvc'], ['aac'], transports: ['hls'], maxBitDepth: 10, pixelFormats: ['yuv420p10le'],
        ));

        self::assertSame(DeliveryKind::Copy, $decision->kind);
        self::assertSame(['mp4', 4, 7, 'hls'], [
            $decision->selection?->container,
            $decision->selection?->videoStreamIndex,
            $decision->selection?->audioStreamIndex,
            $decision->selection?->transport,
        ]);
    }

    public function testAVvcBlurayTitleAtTheSourceQualityIsCopiedOverAdaptiveStreaming(): void
    {
        $title = new DeliverySource(null, 'vvc', 0, 'ac3', 1, 6, 3840, 2160, bitDepth: 10, hdr: true, pixelFormat: 'yuv420p10le',
            discTitle: new DiscTitle(DiscFormat::Bluray, 1));
        $decision = $this->service(new DeploymentProfile())->decide($title, new DeliveryDestination(
            ['mp4'], ['vvc'], ['aac'], maxAudioChannels: 2, transports: ['hls'], maxBitDepth: 10, supportsHdr: true,
            pixelFormats: ['yuv420p10le'], qualityTier: 'source',
        ));

        self::assertSame([DeliveryKind::Copy, null], [$decision->kind, $decision->reason]);
        self::assertSame(['mp4', 'hls'], [$decision->selection?->container, $decision->selection?->transport]);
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

    public function testAnUprightSourceTakesTheTiersUpToItsWidth(): void
    {
        $upright = new DeliverySource('mp4', 'h264', 0, 'aac', 1, 2, 1080, 1920, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p');
        $service = $this->service(new DeploymentProfile());
        $decide = static fn(string $tier, ?int $maxHeight = null): array => $service->decide($upright, new DeliveryDestination(['mp4'], ['h264'], ['aac'], maxHeight: $maxHeight, qualityTier: $tier))
            |> (static fn($decision): array => [$decision->kind, $decision->reason]);

        self::assertSame([DeliveryKind::Encoded, 'requested_quality_requires_encoding'], $decide('720p'));
        self::assertSame(DeliveryKind::Original, $decide('1080p')[0], 'the file already has as many lines');
        self::assertSame([DeliveryKind::Incompatible, 'requested_quality_unavailable'], $decide('1440p'));
        self::assertSame([DeliveryKind::Encoded, 'requested_quality_requires_encoding'], $decide('480p', 1080));
        self::assertSame([DeliveryKind::Incompatible, 'requested_quality_unavailable'], $decide('720p', 1080), 'the upright frame is taller than the destination takes');
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function copiedBlurayVideo(): iterable
    {
        yield 'H.264 over HLS' => ['h264', 'hls', ['hls', 'dash', 'file']];
        yield 'H.264 over DASH' => ['h264', 'dash', ['dash']];
        yield 'HEVC where the destination plays it' => ['hevc', 'hls', ['hls']];
    }

    /**
     * At the Source quality, a Blu-ray title whose video the destination plays is a copy whose AC-3 audio
     * is converted.
     *
     * @param list<string> $transports
     */
    #[DataProvider('copiedBlurayVideo')]
    public function testABlurayTitleWhoseVideoTheDestinationPlaysIsACopyAtTheSourceQuality(string $codec, string $transport, array $transports): void
    {
        $decision = $this->service(new DeploymentProfile())->decide(
            $this->bluray($codec),
            new DeliveryDestination(['mp4'], [$codec], ['aac'], maxAudioChannels: 2, transports: $transports, qualityTier: 'source'),
        );

        self::assertSame(DeliveryKind::Copy, $decision->kind, (string) $decision->reason);
        self::assertNull($decision->reason);
        self::assertSame(['mp4', 0, 1, $transport, false], [
            $decision->selection?->container, $decision->selection?->videoStreamIndex, $decision->selection?->audioStreamIndex, $decision->selection?->transport,
            $decision->selection?->audioPassthrough,
        ]);
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function blurayAudioPassthrough(): iterable
    {
        yield 'TrueHD the destination passes through' => ['truehd', ['ac3', 'eac3', 'dts', 'truehd'], true];
        yield 'DTS the destination passes through' => ['dts', ['dts'], true];
        yield 'TrueHD without passthrough' => ['truehd', [], false];
        yield 'TrueHD where the destination passes only AC-3 through' => ['truehd', ['ac3'], false];
        yield 'LPCM, which no copy carries into MP4' => ['pcm_bluray', ['pcm_bluray', 'truehd'], false];
    }

    /**
     * A Blu-ray title copied at the Source quality keeps its audio for a destination that passes the
     * source codec through, and converts it to stereo AAC for any other.
     *
     * @param list<string> $passthrough
     */
    #[DataProvider('blurayAudioPassthrough')]
    public function testABlurayTitleCopyKeepsTheAudioTheDestinationPassesThrough(string $codec, array $passthrough, bool $kept): void
    {
        $title = new DeliverySource(null, 'hevc', 0, $codec, 1, 8, 3840, 2160, bitDepth: 10, hdr: true, pixelFormat: 'yuv420p10le',
            discTitle: new DiscTitle(DiscFormat::Bluray, 1));

        $decision = $this->service(new DeploymentProfile())->decide($title, new DeliveryDestination(
            ['mp4', 'matroska'], ['hevc'], ['aac'], maxAudioChannels: 2, transports: ['hls'], maxBitDepth: 10, supportsHdr: true,
            pixelFormats: ['yuv420p10le'], qualityTier: 'source', passthroughAudioCodecs: $passthrough,
        ));

        self::assertSame([DeliveryKind::Copy, null], [$decision->kind, $decision->reason]);
        self::assertSame([0, 1, $kept], [$decision->selection?->videoStreamIndex, $decision->selection?->audioStreamIndex, $decision->selection?->audioPassthrough]);
    }

    /** Auto and the tier of the title's own height encode a Blu-ray title as they did before it could be copied. */
    public function testAutoAndTheTiersKeepEncodingABlurayTitle(): void
    {
        $aac = new DeliverySource(null, 'h264', 0, 'aac', 1, 2, 1920, 1080, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Bluray, 1));

        foreach ([null, '1080p'] as $tier) {
            $destination = new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: $tier);
            $converted = $this->service(new DeploymentProfile())->decide($this->bluray(), $destination);
            $copyable = $this->service(new DeploymentProfile())->decide($aac, $destination);

            self::assertSame([DeliveryKind::Encoded, 'audio_codec_unsupported'], [$converted->kind, $converted->reason]);
            self::assertSame([DeliveryKind::Encoded, 'disc_title_requires_encoding'], [$copyable->kind, $copyable->reason]);
        }
    }

    /** @return iterable<string, array{DeliverySource, DeliveryDestination, string}> */
    public static function encodedBlurayTitles(): iterable
    {
        $hls = static fn(array $codecs = ['h264'], array $audio = ['aac'], ?string $tier = 'source', int $bitDepth = 8): DeliveryDestination
            => new DeliveryDestination(['mp4'], $codecs, $audio, transports: ['hls'], maxBitDepth: $bitDepth, qualityTier: $tier);
        $title = static fn(string $codec = 'h264', int $bitDepth = 8): DeliverySource => new DeliverySource(
            null, $codec, 0, 'ac3', 1, 6, 1920, 1080, bitDepth: $bitDepth, hdr: false,
            pixelFormat: $bitDepth === 8 ? 'yuv420p' : 'yuv420p10le', discTitle: new DiscTitle(DiscFormat::Bluray, 1),
        );

        yield 'VC-1 video' => [$title('vc1'), $hls(['h264', 'vc1']), 'disc_title_requires_encoding'];
        yield 'HEVC the destination does not play' => [$title('hevc'), $hls(), 'video_codec_unsupported'];
        yield '10-bit video' => [$title('hevc', 10), $hls(['hevc'], bitDepth: 8), 'video_pixel_format_unsupported'];
        yield 'a smaller tier' => [$title(), $hls(tier: '720p'), 'requested_quality_requires_encoding'];
        yield 'a destination without AAC' => [$title(), $hls(audio: ['opus']), 'audio_codec_unsupported'];
        yield 'a destination without adaptive streaming' => [$title(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], qualityTier: 'source'), 'disc_title_requires_encoding'];
        yield 'burnt-in subtitles' => [$title(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], subtitleBurnIn: true, transports: ['hls'], qualityTier: 'source'), 'subtitle_burn_in_required'];
    }

    #[DataProvider('encodedBlurayTitles')]
    public function testABlurayTitleTheDestinationTakesNoCopyOfIsEncoded(DeliverySource $title, DeliveryDestination $destination, string $reason): void
    {
        $decision = $this->service(new DeploymentProfile())->decide($title, $destination);

        self::assertSame([DeliveryKind::Encoded, $reason], [$decision->kind, $decision->reason]);
    }

    public function testADvdTitleIsEncodedEvenWhenItsStreamsCouldBeCopied(): void
    {
        $title = new DeliverySource(null, 'h264', 0, 'aac', 1, 2, 720, 480, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Dvd, 1));

        foreach ([null, 'source'] as $tier) {
            $decision = $this->service(new DeploymentProfile())->decide($title, new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: $tier));

            self::assertSame([DeliveryKind::Encoded, 'disc_title_requires_encoding'], [$decision->kind, $decision->reason]);
        }
    }

    /** Converting a Blu-ray title's audio is encoding, so a server that encodes no video plays no disc title. */
    public function testADiscTitleIsIncompatibleWhereOnlyCopiesRun(): void
    {
        $destination = new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']);

        foreach ([$this->bluray(), new DeliverySource(null, 'h264', 0, null, null, null, 1920, 1080, bitDepth: 8, hdr: false,
            pixelFormat: 'yuv420p', discTitle: new DiscTitle(DiscFormat::Bluray, 2))] as $title) {
            $decision = $this->service()->decide($title, $destination->withQualityTier('source'));
            self::assertSame([DeliveryKind::Incompatible, 'disc_title_requires_encoding'], [$decision->kind, $decision->reason]);
        }
        self::assertSame(DeliveryKind::Copy, $this->service()->decide($this->source('matroska'), $destination)->kind);
    }

    private function bluray(string $codec = 'h264'): DeliverySource
    {
        return new DeliverySource(null, $codec, 0, 'ac3', 1, 6, 1920, 1080, bitDepth: 8, hdr: false, pixelFormat: 'yuv420p',
            discTitle: new DiscTitle(DiscFormat::Bluray, 1));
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

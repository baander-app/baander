<?php

declare(strict_types=1);

namespace App\Tests\Unit\Media;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Media\Application\DTO\DeliveryDestination;
use App\Media\Application\DTO\DeliveryKind;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\QoL\Application\Port\AllowedQualityTiersPortInterface;
use App\Media\Application\Service\DeliveryCompatibility;
use App\Media\Application\Service\DeliveryDecisionService;
use App\Media\Interface\Resource\DeliveryResource;
use App\Media\Domain\Model\TrackStreamMetadata;
use App\Shared\Application\DTO\DeploymentProfile;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Domain\ValueObject\DiscTitle;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaReadScope;
use App\Transcode\Application\DTO\CompletedVideoArtifact;
use App\Transcode\Application\DTO\CopyPresentation;
use App\Transcode\Application\DTO\CopyPresentationInput;
use App\Transcode\Application\Port\CopyPresentationPortInterface;
use App\Transcode\Application\Port\CompletedVideoArtifactPort;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Transcode\Application\Port\AudioRendition;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;
use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Infrastructure\FFmpeg\WorkerEncoderCapabilitiesSnapshotStore;
use App\Transcode\Infrastructure\VideoQualityChoices;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DeliveryDecisionServiceTest extends TestCase
{
    public function testSelectedIndependentTextAndBitmapNegotiateDifferentVideoOperations(): void
    {
        $videos = $this->video('movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2');
        $metadata = $videos->getSourceMetadata(new PublicId(), LibraryReadScope::unrestricted());
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturnCallback(static fn(PublicId $id, LibraryReadScope $scope, string $key): ?VideoSubtitleAsset => match ($key) {
            's2' => new VideoSubtitleAsset($metadata, 's2', 'subrip', 'embedded', 'revision', 2),
            's3' => new VideoSubtitleAsset($metadata, 's3', 'hdmv_pgs_subtitle', 'embedded', 'revision', 3),
            default => null,
        });
        $service = $this->service(videos: $videos, subtitles: $inventory, profile: new DeploymentProfile());
        foreach ([['s2', true, DeliveryKind::Original, 'independent'], ['s2', false, DeliveryKind::Encoded, 'burn-in'], ['s3', true, DeliveryKind::Encoded, 'burn-in']] as [$key, $renderer, $kind, $mode]) {
            $decision = $service->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], selectedSubtitleKey: $key, subtitleRendererSupported: $renderer));
            self::assertSame($kind, $decision->kind);
            self::assertSame($key, $decision->selectedSubtitleKey);
            self::assertSame($mode, $decision->subtitleDelivery);
            self::assertSame($mode, DeliveryResource::from($decision->withRequestId('request')->withUrl('/signed'))['subtitleDelivery']);
        }
        self::assertSame('subtitle_unavailable', $service->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], selectedSubtitleKey: 's9'))->reason);
        self::assertSame('subtitle_selection_stale', $service->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], selectedSubtitleKey: 's2', selectedSubtitleRevision: 'previous-revision'))->reason);
    }

    public function testABitmapSubtitleOnAFilePlayerKeepsDirectPlaybackButBurnsInWhenAnEncodeIsNeeded(): void
    {
        $videos = $this->video('movie.mkv', 'matroska,webm');
        $metadata = $videos->getSourceMetadata(new PublicId(), LibraryReadScope::unrestricted());
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturn(
            new VideoSubtitleAsset($metadata, 's3', 'hdmv_pgs_subtitle', 'embedded', 'revision', 3),
        );
        $service = $this->service(videos: $videos, subtitles: $inventory, profile: new DeploymentProfile());
        $destination = static fn(array $containers): DeliveryDestination => new DeliveryDestination(
            $containers, ['h264'], ['aac'], transports: ['file', 'hls'],
            selectedSubtitleKey: 's3', selectsTracksInFile: true,
        );

        $direct = $service->video(new Uuid(), new PublicId(), $destination(['matroska']));
        $encoded = $service->video(new Uuid(), new PublicId(), $destination(['mp4']));

        self::assertSame([DeliveryKind::Original, 'independent'], [$direct->kind, $direct->subtitleDelivery]);
        self::assertSame([DeliveryKind::Encoded, 'burn-in'], [$encoded->kind, $encoded->subtitleDelivery]);
    }

    public function testBurnedCacheRequiresTheSameTrackRevisionAndOffset(): void
    {
        $videos = $this->video('movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2');
        $metadata = $videos->getSourceMetadata(new PublicId(), LibraryReadScope::unrestricted());
        $inventory = $this->createStub(VideoSubtitleInventoryPort::class);
        $inventory->method('resolve')->willReturnCallback(static fn(PublicId $id, LibraryReadScope $scope, string $key): VideoSubtitleAsset => new VideoSubtitleAsset($metadata, $key, 'hdmv_pgs_subtitle', 'embedded', 'revision', 2));
        $artifacts = $this->createStub(CompletedVideoArtifactPort::class);
        $artifacts->method('findComplete')->willReturn([new CompletedVideoArtifact(
            '/burned', 'mp4', 'h264', 'aac', 1920, 1080, 2, 0, 1, 8, false, 'hls', 'yuv420p', new PublicId(), 1,
            selectedSubtitleKey: 's2', subtitleRevision: 'revision', subtitleOffsetMs: 500,
        )]);
        $service = $this->service(videos: $videos, subtitles: $inventory, artifacts: $artifacts, profile: new DeploymentProfile());
        foreach ([['s2', 500, DeliveryKind::Cached], ['s3', 500, DeliveryKind::Encoded], ['s2', 0, DeliveryKind::Encoded]] as [$key, $offset, $kind]) {
            $decision = $service->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], selectedSubtitleKey: $key, subtitleOffsetMs: $offset));
            self::assertSame($kind, $decision->kind);
            self::assertSame('burn-in', $decision->subtitleDelivery);
        }
        $off = $service->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls']));
        self::assertSame(DeliveryKind::Copy, $off->kind);
        self::assertSame('off', $off->subtitleDelivery);
    }

    public function testDashOnlyEncodingSelectsTheDashManifestTransport(): void
    {
        $decision = $this->service(videos: $this->video('movie.mkv', 'matroska', 'hevc'), profile: new DeploymentProfile())->video(
            new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['dash']),
        );
        self::assertSame(DeliveryKind::Encoded, $decision->kind);
        self::assertSame('dash', $decision->selection?->transport);
    }

    public function testDashOnlyCopyReturnsTheSelectedManifest(): void
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mkv',
            'movie.mkv',
            100,
            'video/x-matroska',
            'hash',
            'matroska',
            'h264',
            3,
            [['codec' => 'aac', 'channels' => 2, 'streamIndex' => 8, 'isDefault' => true]],
            1920,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
        ));
        $requestId = new Uuid()->toString();
        $presentation = new CopyPresentation(new PublicId(), new PublicId(), $requestId);
        $copies = $this->createMock(CopyPresentationPortInterface::class);
        $copies->expects(self::once())->method('start')->willReturn($presentation);
        $videoId = new PublicId();
        $decision = $this->service(videos: $videos, copies: $copies)->video(
            new Uuid(),
            $videoId,
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['dash']),
            $requestId,
        );

        self::assertSame(DeliveryKind::Copy, $decision->kind);
        self::assertSame('dash', $decision->selection?->transport);
        self::assertSame('/api/transcode/' . $videoId->toString() . '/manifest.mpd', $decision->url);
        self::assertSame($requestId, $decision->requestId);
        self::assertSame($presentation->jobId->toString(), $decision->jobId);
        self::assertSame($presentation->sessionId->toString(), $decision->sessionId);
        self::assertSame(
            $presentation->sessionId->toString(),
            DeliveryResource::from($decision->withUrl('/signed')->withRequestId($requestId))['sessionId'],
        );
    }

    /**
     * The Source quality of a Blu-ray title with H.264 video and AC-3 audio starts a copy of its title,
     * Auto keeps the encode and offers Source, and a server that encodes no video, which could not
     * convert the audio, plays nothing.
     */
    public function testTheSourceQualityOfABlurayTitleStartsACopyOfItsTitleWhileAutoEncodes(): void
    {
        $title = new DiscTitle(DiscFormat::Bluray, 800);
        $videos = $this->discTitleVideos($title, 'h264');
        $requestId = new Uuid()->toString();
        $copies = $this->createMock(CopyPresentationPortInterface::class);
        $copies->expects(self::once())->method('start')
            ->with(self::callback(static fn(CopyPresentationInput $input): bool => $input->discTitle === $title
                && [$input->videoStreamIndex, $input->audioStreamIndex, $input->container] === [0, 1, 'mp4']))
            ->willReturn(new CopyPresentation(new PublicId(), new PublicId(), $requestId));
        $destination = new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls', 'file']);
        $copying = $this->service(videos: $videos, profile: new DeploymentProfile(), copies: $copies);

        $auto = $copying->video(new Uuid(), new PublicId(), $destination, $requestId);
        $source = $copying->video(new Uuid(), new PublicId(), $destination->withQualityTier('source'), $requestId);
        $remux = $this->service(videos: $videos)->video(new Uuid(), new PublicId(), $destination->withQualityTier('source'), $requestId);

        self::assertSame([DeliveryKind::Encoded, 'audio_codec_unsupported'], [$auto->kind, $auto->reason]);
        self::assertTrue($auto->sourceQualityAvailable);
        self::assertSame([DeliveryKind::Copy, null, 'hls'], [$source->kind, $source->reason, $source->selection?->transport]);
        self::assertSame([DeliveryKind::Incompatible, 'disc_title_requires_encoding'], [$remux->kind, $remux->reason]);
    }

    /**
     * A destination that passes TrueHD through gets a copy of a Blu-ray title that keeps the title's
     * TrueHD; a destination without passthrough gets the copy that converts it.
     */
    public function testTheSourceQualityOfABlurayTitleCopiesTheAudioAPassthroughDestinationTakes(): void
    {
        $requestId = new Uuid()->toString();
        $started = [];
        $copies = $this->createStub(CopyPresentationPortInterface::class);
        $copies->method('start')->willReturnCallback(static function (CopyPresentationInput $input) use (&$started, $requestId): CopyPresentation {
            $started[] = $input->audioPassthrough;

            return new CopyPresentation(new PublicId(), new PublicId(), $requestId);
        });
        $service = $this->service(videos: $this->discTitleVideos(new DiscTitle(DiscFormat::Bluray, 800), 'h264', 'truehd'), profile: new DeploymentProfile(), copies: $copies);
        $destination = static fn(array $passthrough): DeliveryDestination => new DeliveryDestination(
            ['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: 'source', passthroughAudioCodecs: $passthrough,
        );

        $passthrough = $service->video(new Uuid(), new PublicId(), $destination(['ac3', 'truehd']), $requestId);
        $converted = $service->video(new Uuid(), new PublicId(), $destination([]), $requestId);

        self::assertSame([DeliveryKind::Copy, true], [$passthrough->kind, $passthrough->selection?->audioPassthrough]);
        self::assertSame([DeliveryKind::Copy, false], [$converted->kind, $converted->selection?->audioPassthrough]);
        self::assertSame([true, false], $started);
    }

    /**
     * A completed copy is reused only by a destination that takes its audio as it is: a copy that converted
     * the title's TrueHD to AAC never serves a passthrough destination, and a copy that kept it never
     * serves one without passthrough.
     */
    public function testACompletedBlurayCopyIsReusedOnlyWithTheAudioHandlingTheDestinationTakes(): void
    {
        $copy = static fn(string $url, string $audioCodec, int $channels, bool $passthrough): CompletedVideoArtifact => new CompletedVideoArtifact(
            $url, 'mp4', 'h264', $audioCodec, 1920, 1080, $channels, 0, 1, 8, false, 'hls', 'yuv420p', new PublicId(), 1, 'copy', 0, true,
            audioPassthrough: $passthrough,
        );
        $artifacts = $this->createStub(CompletedVideoArtifactPort::class);
        $artifacts->method('findComplete')->willReturn([$copy('/aac', 'aac', 2, false), $copy('/truehd', 'truehd', 8, true)]);
        $copies = $this->createMock(CopyPresentationPortInterface::class);
        $copies->expects(self::never())->method('start');
        $service = $this->service(videos: $this->discTitleVideos(new DiscTitle(DiscFormat::Bluray, 800), 'h264', 'truehd'),
            profile: new DeploymentProfile(), artifacts: $artifacts, copies: $copies);
        $destination = static fn(array $passthrough): DeliveryDestination => new DeliveryDestination(
            ['mp4'], ['h264'], ['aac', 'truehd'], transports: ['hls'], qualityTier: 'source', passthroughAudioCodecs: $passthrough,
        );

        $passthrough = $service->video(new Uuid(), new PublicId(), $destination(['truehd']), new Uuid()->toString());
        $converted = $service->video(new Uuid(), new PublicId(), $destination([]), new Uuid()->toString());

        self::assertSame([DeliveryKind::Cached, '/truehd'], [$passthrough->kind, $passthrough->url]);
        self::assertSame([DeliveryKind::Cached, '/aac'], [$converted->kind, $converted->url]);
    }

    /** The kept audio was judged against the passthrough codecs, so the copy that kept it serves a destination that does not decode it. */
    public function testACompletedCopyThatKeptItsAudioServesAPassthroughDestinationThatDoesNotDecodeIt(): void
    {
        $artifacts = $this->createStub(CompletedVideoArtifactPort::class);
        $artifacts->method('findComplete')->willReturn([new CompletedVideoArtifact(
            '/truehd', 'mp4', 'h264', 'truehd', 1920, 1080, 8, 0, 1, 8, false, 'hls', 'yuv420p', new PublicId(), 1, 'copy', 0, true,
            audioPassthrough: true,
        )]);
        $service = $this->service(videos: $this->discTitleVideos(new DiscTitle(DiscFormat::Bluray, 800), 'h264', 'truehd'),
            profile: new DeploymentProfile(), artifacts: $artifacts);

        $decision = $service->video(new Uuid(), new PublicId(), new DeliveryDestination(
            ['mp4'], ['h264'], ['aac'], maxAudioChannels: 2, transports: ['hls'], qualityTier: 'source', passthroughAudioCodecs: ['truehd'],
        ), new Uuid()->toString());

        self::assertSame([DeliveryKind::Cached, '/truehd'], [$decision->kind, $decision->url]);
    }

    /**
     * A destination that picks the audio track inside the file plays the original file whichever of its
     * tracks is selected; one that does not still gets the selected track remuxed or encoded.
     */
    public function testADestinationThatSelectsTracksInTheFileGetsTheOriginalForAnyAudioTrack(): void
    {
        $service = $this->service(videos: $this->hdrMovie(), profile: new DeploymentProfile());
        $player = static fn(bool $selectsTracks): DeliveryDestination => new DeliveryDestination(
            ['matroska', 'mp4'], ['hevc'], ['aac', 'ac3', 'eac3', 'truehd'], audioStreamIndex: 2, transports: ['file', 'hls'],
            maxBitDepth: 10, supportsHdr: true, pixelFormats: ['yuv420p10le'], selectsTracksInFile: $selectsTracks,
        );

        $selecting = $service->video(new Uuid(), new PublicId(), $player(true), new Uuid()->toString());
        $remuxing = $service->video(new Uuid(), new PublicId(), $player(false), new Uuid()->toString());

        self::assertSame([DeliveryKind::Original, null], [$selecting->kind, $selecting->reason]);
        self::assertSame([DeliveryKind::Encoded, 'container_unsupported'], [$remuxing->kind, $remuxing->reason]);
        self::assertSame(2, $remuxing->selection?->audioStreamIndex);
    }

    /** A 10-bit HDR source plays as the original file where the destination declares HDR and ten bits, and is encoded where it does not. */
    public function testA10BitHdrSourcePlaysAsTheOriginalWhereTheDestinationDeclaresHdr(): void
    {
        $service = $this->service(videos: $this->hdrMovie(), profile: new DeploymentProfile());
        $player = static fn(int $bitDepth, bool $hdr): DeliveryDestination => new DeliveryDestination(
            ['matroska'], ['hevc'], ['truehd'], transports: ['file', 'hls'], maxBitDepth: $bitDepth, supportsHdr: $hdr, pixelFormats: ['yuv420p10le'],
        );

        $hdr = $service->video(new Uuid(), new PublicId(), $player(10, true), new Uuid()->toString());
        $sdr = $service->video(new Uuid(), new PublicId(), $player(8, false), new Uuid()->toString());

        self::assertSame(DeliveryKind::Original, $hdr->kind);
        self::assertSame([DeliveryKind::Encoded, 'video_bit_depth_unsupported'], [$sdr->kind, $sdr->reason]);
    }

    /** A Matroska film with 10-bit HDR10 HEVC, its default TrueHD 7.1 at stream 1 and an alternate AC-3 5.1 at stream 2. */
    private function hdrMovie(): VideoPortInterface
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/Heat (1995).mkv',
            'Heat (1995).mkv',
            100,
            'video/x-matroska',
            'hash',
            'matroska,webm',
            'hevc',
            0,
            [['codec' => 'truehd', 'channels' => 8, 'streamIndex' => 1, 'isDefault' => true],
                ['codec' => 'ac3', 'channels' => 6, 'streamIndex' => 2, 'isDefault' => false]],
            3840,
            2160,
            23.976,
            7260.0,
            pixFmt: 'yuv420p10le',
            colorSpace: ['transfer' => 'smpte2084'],
        ));

        return $videos;
    }

    public function testADvdTitleIsEncodedAndNeverStartsACopyEvenWithCopyableStreams(): void
    {
        $copies = $this->createMock(CopyPresentationPortInterface::class);
        $copies->expects(self::never())->method('start');
        $destination = new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls', 'file']);

        $encoded = $this->service(videos: $this->discTitleVideos(new DiscTitle(DiscFormat::Dvd, 1), 'h264', 'aac'), profile: new DeploymentProfile(), copies: $copies)
            ->video(new Uuid(), new PublicId(), $destination, new Uuid()->toString());

        self::assertSame([DeliveryKind::Encoded, 'disc_title_requires_encoding'], [$encoded->kind, $encoded->reason]);
        self::assertSame([0, 1, 'hls'], [$encoded->selection?->videoStreamIndex, $encoded->selection?->audioStreamIndex, $encoded->selection?->transport]);
    }

    public function testTheOriginalFilePlaysWhereItsContainerItsVideoAndItsDefaultAudioPlay(): void
    {
        $source = $this->video('movie.mkv', 'matroska,webm', audioCodec: 'dts')
            ->getSourceMetadata(new PublicId(), LibraryReadScope::unrestricted());
        self::assertNotNull($source);
        $service = $this->service();

        self::assertTrue($service->playsOriginal($source, new DeliveryDestination(['matroska'], ['h264'], ['dts'])));
        self::assertFalse($service->playsOriginal($source, new DeliveryDestination(['matroska'], ['h264'], ['aac', 'ac3'])));
        self::assertFalse($service->playsOriginal($source, new DeliveryDestination(['matroska'], ['hevc'], ['dts'])));
        self::assertFalse($service->playsOriginal($source, new DeliveryDestination(['mp4'], ['h264'], ['dts'])));
    }

    public function testADiscTitleNeverPlaysAsAnOriginalFile(): void
    {
        $source = $this->discTitleVideos(new DiscTitle(DiscFormat::Dvd, 1), 'h264', 'aac')
            ->getSourceMetadata(new PublicId(), LibraryReadScope::unrestricted());
        self::assertNotNull($source);

        self::assertFalse($this->service()->playsOriginal($source, new DeliveryDestination(['mpegts', 'mp4'], ['h264'], ['aac'])));
    }

    private function discTitleVideos(DiscTitle $title, string $videoCodec, string $audioCodec = 'ac3'): VideoPortInterface
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/Heat',
            'BDMV',
            0,
            'application/octet-stream',
            str_repeat('a', 32),
            'mpegts',
            $videoCodec,
            0,
            [['codec' => $audioCodec, 'channels' => 6, 'streamIndex' => 1, 'isDefault' => true]],
            1920,
            1080,
            23.976,
            7260.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
            discTitle: $title,
        ));

        return $videos;
    }

    /** @return iterable<string, array{string, string, string, string, string}> */
    public static function originalContainers(): iterable
    {
        yield 'mp4' => ['movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', 'mp4', 'h264', 'aac'];
        yield 'mov' => ['movie.mov', 'mov,mp4,m4a,3gp,3g2,mj2', 'mov', 'h264', 'aac'];
        yield 'matroska' => ['movie.mkv', 'matroska,webm', 'matroska', 'h264', 'aac'];
        yield 'webm' => ['movie.webm', 'matroska,webm', 'webm', 'vp9', 'opus'];
        yield 'matroska named webm' => ['movie.webm', 'matroska,webm', 'matroska', 'h264', 'aac'];
    }

    #[DataProvider('originalContainers')]
    public function testTheContainerIsNamedFromTheProbeAndTheExtensionNotTheServedType(
        string $filename,
        string $format,
        string $container,
        string $videoCodec,
        string $audioCodec,
    ): void {
        $decision = $this->service(videos: $this->video($filename, $format, $videoCodec, $audioCodec))->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination([$container], [$videoCodec], [$audioCodec]),
        );

        self::assertSame(DeliveryKind::Original, $decision->kind);
    }

    public function testAnH264FileNamedWebMIsNotOfferedAsTheOriginalToADestinationThatPlaysOnlyWebM(): void
    {
        $decision = $this->service(videos: $this->video('clip.webm', 'matroska,webm'))->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(['webm'], ['h264'], ['aac']),
        );

        self::assertNotSame(DeliveryKind::Original, $decision->kind);
    }

    public function testAFormatNoVideoContainerIsReadByIsNeverOfferedAsTheOriginal(): void
    {
        $decision = $this->service(videos: $this->video('Holiday Clip (2021).mkv', 'mpegts'))->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(['mpegts', 'matroska'], ['h264'], ['aac']),
        );

        self::assertNotSame(DeliveryKind::Original, $decision->kind);
        self::assertSame('container_unsupported', $decision->reason);
    }

    public function testATrackWithoutAStoredContainerFormatIsNamedByItsExtension(): void
    {
        $metadata = new TrackStreamMetadata('track', 'song.mp3', '/library/song.mp3', 'application/octet-stream', 100, 'mp3', 128000, 48000, 2, 10.0);

        $decision = $this->service(metadata: $metadata)->track(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(['mp3'], audioCodecs: ['mp3']),
        );

        self::assertSame(DeliveryKind::Original, $decision->kind);
        self::assertNull($decision->sourceQualityAvailable, 'a track has no source quality');
    }

    public function testFailedNativeSourceCanOnlyFallBackToPermittedEncoding(): void
    {
        $metadata = new TrackStreamMetadata(
            'track',
            'song.mp3',
            '/library/song.mp3',
            'audio/mpeg',
            100,
            'mp3',
            128000,
            48000,
            2,
            10.0,
            'mp3',
            0,
            '0123456789abcdef',
        );
        $destination = new DeliveryDestination(['mp3'], audioCodecs: ['mp3'], sourcePlaybackFailed: true);
        $full = $this->service(profile: new DeploymentProfile(), metadata: $metadata)->track(
            new Uuid(),
            new PublicId(),
            $destination,
        );
        self::assertSame(DeliveryKind::Encoded, $full->kind);
        self::assertSame('browser_rejected_source', $full->reason);
        $remux = $this->service(metadata: $metadata)->track(new Uuid(), new PublicId(), $destination);
        self::assertSame(DeliveryKind::Incompatible, $remux->kind);
        self::assertSame('browser_rejected_source', $remux->reason);
        $disabled = $this->service(enabled: false, profile: new DeploymentProfile(), metadata: $metadata)->track(
            new Uuid(),
            new PublicId(),
            $destination,
        );
        self::assertSame(DeliveryKind::Incompatible, $disabled->kind);
        self::assertSame('audio_transcoding_disabled', $disabled->reason);
    }

    public function testIndependentSubtitlesDoNotForceAdaptiveVideoDelivery(): void
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mp4',
            'movie.mp4',
            100,
            'video/mp4',
            'hash',
            'mov,mp4,m4a,3gp,3g2,mj2',
            'h264',
            0,
            [['codec' => 'aac', 'channels' => 2, 'streamIndex' => 1, 'isDefault' => true]],
            1920,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
            hasSubtitles: true,
        ));
        $service = $this->service(videos: $videos);
        $decision = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                transports: [
                    'file',
                    'hls',
                ],
            ),
        );
        self::assertSame(DeliveryKind::Original, $decision->kind);
        $unsupported = $service->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac']));
        self::assertSame(DeliveryKind::Original, $unsupported->kind);
    }

    public function testAuthorizationRunsBeforeMetadataLookup(): void
    {
        $access = $this->createStub(PlaybackMediaAccessInterface::class);
        $access->method('assertVideoAccess')->willThrowException(new ConflictException('Denied.'));
        $videos = $this->createMock(VideoPortInterface::class);
        $videos->expects(self::never())->method('getSourceMetadata');
        $this->expectException(ConflictException::class);
        $this->service($access, $videos)->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
            ),
        );
    }

    public function testSelectedAbsoluteStreamIndexMustExist(): void
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mkv',
            'movie.mkv',
            100,
            'video/x-matroska',
            'hash',
            'matroska',
            'h264',
            3,
            [['codec' => 'aac', 'channels' => 2, 'streamIndex' => 8, 'isDefault' => true]],
            1920,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['primaries' => 'bt709', 'transfer' => 'bt709', 'matrix' => 'bt709'],
        ));
        $service = $this->service($this->createStub(PlaybackMediaAccessInterface::class), $videos);
        $missing = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                audioStreamIndex: 0,
            ),
        );
        self::assertSame('audio_stream_unavailable', $missing->reason);
        self::assertNull($missing->sourceQualityAvailable, 'a selection refused before the source is read leaves the source quality unjudged');
        $copy = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                audioStreamIndex: 8,
                transports: ['hls'],
            ),
        );
        self::assertSame(DeliveryKind::Copy, $copy->kind);
        self::assertSame(8, $copy->selection?->audioStreamIndex);
        self::assertNull($copy->url);
        self::assertTrue($copy->sourceQualityAvailable);
    }

    public function testAlternateAudioCannotUseTheUnchangedOriginal(): void
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mp4',
            'movie.mp4',
            100,
            'video/mp4',
            'hash',
            'mov,mp4,m4a,3gp,3g2,mj2',
            'h264',
            3,
            [['codec' => 'aac', 'channels' => 2, 'streamIndex' => 8, 'isDefault' => true],
                ['codec' => 'aac', 'channels' => 2, 'streamIndex' => 11, 'isDefault' => false]],
            1920,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
        ));
        $service = $this->service(videos: $videos);
        $default = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                audioStreamIndex: 8,
            ),
        );
        self::assertSame(DeliveryKind::Original, $default->kind);
        $alternate = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                audioStreamIndex: 11,
                transports: [
                    'file',
                    'hls',
                ],
            ),
        );
        self::assertSame(DeliveryKind::Copy, $alternate->kind);
        self::assertSame(11, $alternate->selection?->audioStreamIndex);
        self::assertNull($alternate->url);
        $unsupported = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                audioStreamIndex: 11,
            ),
        );
        self::assertSame(DeliveryKind::Incompatible, $unsupported->kind);
        self::assertSame('container_unsupported', $unsupported->reason);
        $full = $this->service(videos: $videos, profile: new DeploymentProfile())->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                audioStreamIndex: 11,
            ),
        );
        self::assertSame(DeliveryKind::Encoded, $full->kind);
    }

    public function testAudioCorrectionRequiresEncodingAndBypassesUncorrectedArtifacts(): void
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mp4',
            'movie.mp4',
            100,
            'video/mp4',
            'hash',
            'mp4',
            'h264',
            0,
            [[
                'codec' => 'aac',
                'channels' => 2,
                'streamIndex' => 2,
                'isDefault' => true,
            ]],
            1920,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
        ));
        foreach ([-10000, 750, 10000] as $offset) {
            $destination = new DeliveryDestination(['mp4'], ['h264'], ['aac'], audioOffsetMs: $offset);
            $decision = $this->service(videos: $videos, profile: new DeploymentProfile())->video(
                new Uuid(),
                new PublicId(),
                $destination,
            );
            self::assertSame(DeliveryKind::Encoded, $decision->kind);
            self::assertSame('audio_timing_correction_required', $decision->reason);
            self::assertNull($decision->artifact);
            self::assertSame(
                DeliveryKind::Incompatible,
                $this->service(videos: $videos)->video(
                    new Uuid(),
                    new PublicId(),
                    $destination,
                )->kind,
            );
        }
    }

    public function testCompatibleCachedAudioIsReadWithoutAdmission(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('open');
        $audio->expects(self::once())->method('findComplete')->willReturn(AudioRendition::complete(
            AudioRenditionFormat::Mp3,
            '/cache/audio.mp3',
        ));
        $decision = $this->service(audio: $audio)->track(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp3'],
                audioCodecs: ['mp3'],
            ),
        );
        self::assertSame(DeliveryKind::Cached, $decision->kind);
        self::assertStringContainsString('format=mp3', (string) $decision->url);
    }

    public function testRemuxCanReadCompatibleCompleteAudioWithEncodingToggleOff(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('open');
        $audio->expects(self::once())->method('findComplete')->willReturn(AudioRendition::complete(
            AudioRenditionFormat::Mp3,
            '/cache/audio.mp3',
        ));
        $result = $this->service(audio: $audio, enabled: false)->track(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp3'],
                audioCodecs: ['mp3'],
            ),
        );
        self::assertSame(DeliveryKind::Cached, $result->kind);
    }

    public function testScannedAacSelectsOwnedMp4CopyWithItsAbsoluteStream(): void
    {
        $metadata = new TrackStreamMetadata(
            'track',
            'song.aac',
            '/library/song.aac',
            'audio/aac',
            100,
            'aac',
            128000,
            48000,
            2,
            10.0,
            'aac',
            3,
            '0123456789abcdef',
        );
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('open');
        $audio->expects(self::never())->method('openCopy');
        $audio->expects(self::once())->method('findCompleteCopy')->with(
            self::anything(),
            '/library/song.aac',
            '0123456789abcdef',
            3,
        )->willReturn(null);
        $decision = $this->service(audio: $audio, enabled: false, metadata: $metadata)->track(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                audioCodecs: ['aac'],
            ),
        );
        self::assertSame(DeliveryKind::Copy, $decision->kind);
        self::assertStringContainsString('mode=copy', (string) $decision->url);
        self::assertStringContainsString('index=3', (string) $decision->url);
    }

    public function testAudioToggleSkipsCacheAndReturnsTerminalReason(): void
    {
        $audio = $this->createMock(AudioRenditionPortInterface::class);
        $audio->expects(self::never())->method('findComplete');
        $decision = $this->service(audio: $audio, enabled: false, profile: new DeploymentProfile())->track(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp3'],
                audioCodecs: ['mp3'],
            ),
        );
        self::assertSame(DeliveryKind::Incompatible, $decision->kind);
        self::assertSame('audio_transcoding_disabled', $decision->reason);
    }

    public function testCompleteVideoArtifactMustMatchSelectedStreamsAndDestination(): void
    {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mkv',
            'movie.mkv',
            100,
            'video/x-matroska',
            'hash',
            'matroska',
            'h264',
            3,
            [['codec' => 'aac', 'channels' => 2, 'streamIndex' => 8, 'isDefault' => true]],
            1920,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
        ));
        $artifacts = $this->createStub(CompletedVideoArtifactPort::class);
        $artifacts->method('findComplete')->willReturn([
            new CompletedVideoArtifact(
                '/wrong-stream',
                'mp4',
                'h264',
                'aac',
                1920,
                1080,
                2,
                3,
                1,
                8,
                false,
                'hls',
                'yuv420p',
                new PublicId(),
                1,
            ),
            new CompletedVideoArtifact(
                '/wrong-bit-depth',
                'mp4',
                'h264',
                'aac',
                1920,
                1080,
                2,
                3,
                8,
                10,
                false,
                'hls',
                'yuv420p',
                new PublicId(),
                1,
            ),
            new CompletedVideoArtifact(
                '/accepted',
                'mp4',
                'h264',
                'aac',
                1920,
                1080,
                2,
                3,
                8,
                8,
                false,
                'hls',
                'yuv420p',
                new PublicId(),
                1,
            ),
        ]);
        $service = $this->service(videos: $videos, artifacts: $artifacts);
        $result = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                transports: ['hls'],
            ),
        );
        self::assertSame(DeliveryKind::Cached, $result->kind);
        self::assertSame('/accepted', $result->url);
    }

    #[DataProvider('manualPresentations')]
    public function testManualQualityReusesOnlyTheExactCompletedTierWithoutProducerSlots(
        int $audioOffsetMs,
        bool $sourcePlaybackFailed,
        bool $qualityAllowed,
        bool $sourceCopy,
        int $sourceWidth = 1920,
    ): void {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/movie.mkv',
            'movie.mkv',
            100,
            'video/x-matroska',
            'hash',
            'matroska',
            'h264',
            3,
            [['codec' => 'aac', 'channels' => 2, 'streamIndex' => 8, 'isDefault' => true]],
            $sourceWidth,
            1080,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
        ));
        $artifacts = $this->createStub(CompletedVideoArtifactPort::class);
        $artifacts->method('findComplete')->willReturn([
            new CompletedVideoArtifact(
                '/wrong-tier',
                'mp4',
                'h264',
                'aac',
                1280,
                720,
                2,
                3,
                8,
                8,
                false,
                'hls',
                'yuv420p',
                new PublicId(),
                1,
                $sourceCopy ? 'copy' : '1080p',
                $audioOffsetMs,
                $sourceCopy,
            ),
            new CompletedVideoArtifact(
                '/wrong-bit-depth',
                'mp4',
                'h264',
                'aac',
                $sourceWidth,
                1080,
                2,
                3,
                8,
                10,
                false,
                'hls',
                'yuv420p',
                new PublicId(),
                1,
                $sourceCopy ? 'copy' : '1080p',
                $audioOffsetMs,
                $sourceCopy,
            ),
            new CompletedVideoArtifact(
                '/accepted',
                'mp4',
                'h264',
                'aac',
                $sourceWidth,
                1080,
                2,
                3,
                8,
                8,
                false,
                'hls',
                'yuv420p',
                new PublicId(),
                1,
                $sourceCopy ? 'copy' : '1080p',
                $audioOffsetMs,
                $sourceCopy,
            ),
        ]);
        $service = $this->service(
            videos: $videos,
            profile: new DeploymentProfile(videoEncoderSlots: 0),
            artifacts: $artifacts,
            qualityAllowed: $qualityAllowed,
        );
        $result = $service->video(
            new Uuid(),
            new PublicId(),
            new DeliveryDestination(
                ['mp4'],
                ['h264'],
                ['aac'],
                transports: ['hls'],
                sourcePlaybackFailed: $sourcePlaybackFailed,
                audioOffsetMs: $audioOffsetMs,
                qualityTier: '1080p',
            ),
        );
        if (!$qualityAllowed) {
            self::assertSame(DeliveryKind::Incompatible, $result->kind);
            self::assertSame('requested_quality_unavailable', $result->reason);
            return;
        }
        self::assertSame(DeliveryKind::Cached, $result->kind);
        self::assertSame('/accepted', $result->url);
    }

    /** @return iterable<string, array{int, bool, bool, bool, int}> */
    public static function manualPresentations(): iterable
    {
        yield 'uncorrected source' => [0, false, true, false, 1920];
        yield 'corrected audio after source failure' => [-750, true, true, false, 1920];
        yield 'policy denied cached tier' => [0, false, false, false, 1920];
        yield 'completed source copy without a producer' => [0, false, true, true, 1920];
        yield 'source copy keeps source aspect dimensions' => [0, false, true, true, 2048];
    }

    #[DataProvider('sourceQualityDestinations')]
    public function testTheSourceQualityIsOfferedOnlyToADestinationThatPlaysIt(
        ?DeploymentProfile $profile,
        string $filename,
        string $format,
        DeliveryDestination $destination,
        bool $encodesSource,
        bool $offered,
    ): void {
        $copies = $this->createMock(CopyPresentationPortInterface::class);
        $copies->expects(self::never())->method('start');

        $decision = $this->service(videos: $this->video($filename, $format), profile: $profile, copies: $copies, encodesSource: $encodesSource)
            ->video(new Uuid(), new PublicId(), $destination);

        self::assertSame($offered, $decision->sourceQualityAvailable);
        self::assertSame($offered, DeliveryResource::from($decision)['sourceQualityAvailable']);
    }

    /** @return iterable<string, array{?DeploymentProfile, string, string, DeliveryDestination, bool, bool}> */
    public static function sourceQualityDestinations(): iterable
    {
        $plays = new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['file', 'hls']);
        $hevcOnly = new DeliveryDestination(['mp4'], ['hevc'], ['aac'], transports: ['hls']);
        yield 'original file on a server without video encoding' => [null, 'movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', $plays, false, true];
        yield 'copy on a server without video encoding, judged without starting it' => [null, 'movie.mkv', 'matroska,webm', $plays, false, true];
        yield 'neither the original nor a copy plays where nothing encodes video' => [null, 'movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', $hevcOnly, true, false];
        yield 'an encode at the source frame' => [new DeploymentProfile(), 'movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', $hevcOnly, true, true];
        yield 'an encode the quality policy does not qualify' => [new DeploymentProfile(), 'movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', $hevcOnly, false, false];
        yield 'a destination smaller than the source' => [new DeploymentProfile(), 'movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2',
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], maxWidth: 1280, maxHeight: 720, transports: ['file', 'hls']), true, false];
        yield 'beside a manual tier' => [null, 'movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2',
            new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['file', 'hls'], qualityTier: '1080p'), false, true];
    }

    #[DataProvider('sourceFramesUnderAPolicyTo720p')]
    public function testTheSourceQualityIsOfferedOnlyWhereThePolicyQualifiesTheTierItsPixelsNeed(int $width, int $height, bool $offered): void
    {
        $policy = $this->createStub(AllowedQualityTiersPortInterface::class);
        $policy->method('qualifiedTierNames')->willReturn(['360p', '480p', '720p']);
        $snapshotPath = sys_get_temp_dir() . '/baander-delivery-capabilities-' . bin2hex(random_bytes(6)) . '.json';
        $snapshots = new WorkerEncoderCapabilitiesSnapshotStore($snapshotPath);
        // libx265 takes every frame, so only the quality policy can refuse the encode.
        $snapshots->publish(EncoderProfile::fromEncoderName('libx265'), 1.0, 'worker.baander.app');

        try {
            $decision = $this->service(
                videos: $this->video('movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', width: $width, height: $height),
                profile: new DeploymentProfile(),
                qualityChoices: new VideoQualityChoices($policy, $snapshots),
            )->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['hevc'], ['aac'], transports: ['hls']));
        } finally {
            unlink($snapshotPath);
        }

        self::assertSame($offered, $decision->sourceQualityAvailable);
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function sourceFramesUnderAPolicyTo720p(): iterable
    {
        yield 'crafted 8192x360 frame, whose pixels need 1440p' => [8192, 360, false];
        yield '640x360 frame through 360p' => [640, 360, true];
    }

    public function testRequestingTheSourceQualityEncodesOnlyWhereThePolicyQualifiesTheEncode(): void
    {
        $destination = new DeliveryDestination(['mp4'], ['hevc'], ['aac'], transports: ['hls'], qualityTier: 'source');
        $video = $this->video('movie.mp4', 'mov,mp4,m4a,3gp,3g2,mj2');

        $encoded = $this->service(videos: $video, profile: new DeploymentProfile())->video(new Uuid(), new PublicId(), $destination);
        $refused = $this->service(videos: $video, profile: new DeploymentProfile(), encodesSource: false)->video(new Uuid(), new PublicId(), $destination);

        self::assertSame(DeliveryKind::Encoded, $encoded->kind);
        self::assertSame([0, 1, 'hls'], [$encoded->selection?->videoStreamIndex, $encoded->selection?->audioStreamIndex, $encoded->selection?->transport]);
        self::assertSame(DeliveryKind::Incompatible, $refused->kind);
        self::assertSame('requested_quality_unavailable', $refused->reason);
    }

    public function testTheSourceQualityReusesASourceEncodeOrACopyButNeverATierAtTheSameFrame(): void
    {
        $artifact = static fn(string $url, string $tier, bool $copy): CompletedVideoArtifact => new CompletedVideoArtifact(
            $url, 'mp4', 'h264', 'aac', 1920, 1080, 2, 0, 1, 8, false, 'hls', 'yuv420p', new PublicId(), 1, $tier, 0, $copy,
        );
        foreach ([[$artifact('/source', 'source', false), '/source'], [$artifact('/copy', 'copy', true), '/copy']] as [$reusable, $url]) {
            $artifacts = $this->createStub(CompletedVideoArtifactPort::class);
            $artifacts->method('findComplete')->willReturn([$artifact('/tier', '1080p', false), $reusable]);

            $decision = $this->service(videos: $this->video('movie.mkv', 'matroska,webm'), profile: new DeploymentProfile(), artifacts: $artifacts)
                ->video(new Uuid(), new PublicId(), new DeliveryDestination(['mp4'], ['h264'], ['aac'], transports: ['hls'], qualityTier: 'source'));

            self::assertSame(DeliveryKind::Cached, $decision->kind);
            self::assertSame($url, $decision->url);
        }
    }

    /** A source whose served type is unknown, so only its probe and extension can name the container. */
    private function video(
        string $filename,
        string $format,
        string $videoCodec = 'h264',
        string $audioCodec = 'aac',
        int $width = 1920,
        int $height = 1080,
    ): VideoPortInterface {
        $videos = $this->createStub(VideoPortInterface::class);
        $videos->method('getSourceMetadata')->willReturn(new VideoSourceMetadata(
            new Uuid(),
            new PublicId()->toString(),
            '/library/' . $filename,
            $filename,
            100,
            'application/octet-stream',
            'hash',
            $format,
            $videoCodec,
            0,
            [['codec' => $audioCodec, 'channels' => 2, 'streamIndex' => 1, 'isDefault' => true]],
            $width,
            $height,
            24.0,
            100.0,
            pixFmt: 'yuv420p',
            colorSpace: ['transfer' => 'bt709'],
        ));

        return $videos;
    }

    private function service(
        ?PlaybackMediaAccessInterface $access = null,
        ?VideoPortInterface $videos = null,
        ?AudioRenditionPortInterface $audio = null,
        bool $enabled = true,
        ?DeploymentProfile $profile = null,
        ?CompletedVideoArtifactPort $artifacts = null,
        ?TrackStreamMetadata $metadata = null,
        ?CopyPresentationPortInterface $copies = null,
        bool $qualityAllowed = true,
        ?VideoSubtitleInventoryPort $subtitles = null,
        bool $encodesSource = true,
        ?VideoQualityChoicesPortInterface $qualityChoices = null,
    ): DeliveryDecisionService {
        $profile ??= new DeploymentProfile('remux', 2, 4, 1, sharedCopySlots: 2);
        $scopes = $this->createStub(MediaReadScopeProviderInterface::class);
        $scopes->method('forUser')->willReturn(MediaReadScope::authenticated(
            new Uuid(),
            LibraryReadScope::unrestricted(),
        ));
        $streams = $this->createStub(StreamPortInterface::class);
        $streams->method('getTrackMetadata')->willReturn($metadata ?? new TrackStreamMetadata(
            new PublicId()->toString(),
            'song.flac',
            '/library/song.flac',
            'audio/flac',
            100,
            'flac',
            1000000,
            48000,
            2,
            10.0,
        ));
        $streams->method('resolveTrackPath')->willReturn($metadata->filePath ?? '/library/song.flac');
        $settings = $this->createStub(SystemSettingsPortInterface::class);
        $settings->method('get')->willReturnCallback(static fn(string $key): mixed => $key === TranscodeSettingDefinitions::ENABLED ? $enabled : 192);
        if ($qualityChoices === null) {
            $qualityChoices = $this->createStub(VideoQualityChoicesPortInterface::class);
            $qualityChoices->method('choices')->willReturnCallback(static fn(?int $width, ?int $height): array => [
                ...($width === null || $height === null ? [] : [['id' => 'source', 'label' => sprintf('Source (%dp)', $height), 'width' => $width, 'height' => $height]]),
                ...($qualityAllowed ? [['id' => '1080p', 'label' => '1080p', 'width' => 1920, 'height' => 1080]] : []),
            ]);
            $qualityChoices->method('encodesSource')->willReturn($encodesSource);
        }
        return new DeliveryDecisionService(
            $access ?? $this->createStub(PlaybackMediaAccessInterface::class),
            $scopes,
            $videos ?? $this->createStub(VideoPortInterface::class),
            $streams,
            new DeliveryCompatibility(new MediaExecutionPolicy($profile)),
            new MediaExecutionPolicy($profile),
            $audio ?? $this->createStub(AudioRenditionPortInterface::class),
            $settings,
            $artifacts ?? $this->createStub(CompletedVideoArtifactPort::class),
            $copies ?? $this->createStub(CopyPresentationPortInterface::class),
            $qualityChoices,
            $subtitles,
        );
    }
}

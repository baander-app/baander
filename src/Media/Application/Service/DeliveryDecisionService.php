<?php

declare(strict_types=1);

namespace App\Media\Application\Service;

use App\Catalog\Application\Dto\VideoSourceMetadata;
use App\Catalog\Application\Dto\VideoSubtitleAsset;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoSubtitleInventoryPort;
use App\Media\Application\DTO\DeliveryDecision;
use App\Media\Application\DTO\DeliveryDestination;
use App\Media\Application\DTO\DeliveryKind;
use App\Media\Application\DTO\DeliverySource;
use App\Media\Application\DTO\DeliverySelection;
use App\Media\Application\Port\DeliveryDecisionPortInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Media\Application\Port\OriginalPlayabilityInterface;
use App\Media\Application\Port\PlaybackMediaAccessInterface;
use App\Media\Application\Port\PlaybackMediaUnavailable;
use App\Media\Application\Port\StreamPortInterface;
use App\Media\Application\Port\VideoQualityChoicesPortInterface;
use App\Party\Application\Port\PartyPlaybackGrantPortInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MediaContainer;
use App\Shared\Domain\ValueObject\MediaKind;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\DTO\CompletedVideoArtifact;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\AudioRenditionPortInterface;
use App\Transcode\Application\Port\CompletedVideoArtifactPort;
use App\Transcode\Application\Port\CopyPresentationPortInterface;
use App\Transcode\Application\DTO\CopyPresentationInput;
use App\Transcode\Application\Settings\TranscodeSettingDefinitions;

final readonly class DeliveryDecisionService implements DeliveryDecisionPortInterface, OriginalPlayabilityInterface
{
    /** Bitmap subtitle codecs a browser cannot render over the video, but a file player can render from the source. */
    private const array BITMAP_SUBTITLE_CODECS = ['hdmv_pgs_subtitle', 'dvd_subtitle', 'dvb_subtitle'];

    public function __construct(
        private PlaybackMediaAccessInterface $access,
        private MediaReadScopeProviderInterface $scopes,
        private VideoPortInterface $videos,
        private StreamPortInterface $streams,
        private DeliveryCompatibility $compatibility,
        private MediaExecutionPolicyInterface $policy,
        private AudioRenditionPortInterface $audio,
        private SystemSettingsPortInterface $settings,
        private CompletedVideoArtifactPort $videoArtifacts,
        private CopyPresentationPortInterface $copyPresentations,
        private VideoQualityChoicesPortInterface $qualityChoices,
        private ?VideoSubtitleInventoryPort $subtitles = null,
        private ?PartyPlaybackGrantPortInterface $parties = null,
    ) {}

    public function video(Uuid $owner, PublicId $id, DeliveryDestination $destination, ?string $requestId = null, ?PublicId $party = null): DeliveryDecision
    {
        $decision = $this->decideVideo($owner, $id, $destination, $requestId, $party);
        if ($decision->kind === DeliveryKind::Incompatible) {
            return $decision;
        }
        return $decision->withSubtitle(
            $destination->selectedSubtitleKey,
            $destination->selectedSubtitleKey === null ? 'off'
                : ($decision->reason === 'subtitle_burn_in_required' ? 'burn-in' : 'independent'),
        );
    }

    private function decideVideo(Uuid $owner, PublicId $id, DeliveryDestination $destination, ?string $requestId, ?PublicId $party): DeliveryDecision
    {
        $scope = $this->videoScope($owner, $id, $party);
        $subtitle = null;
        $embeddedBitmapSubtitle = false;
        if ($destination->selectedSubtitleKey !== null) {
            $subtitle = $this->subtitles?->resolve($id, $scope, $destination->selectedSubtitleKey);
            if ($subtitle === null || $subtitle->sourceKind === 'font') {
                return new DeliveryDecision(DeliveryKind::Incompatible, 'subtitle_unavailable');
            }
            if ($destination->selectedSubtitleRevision !== null && $destination->selectedSubtitleRevision !== $subtitle->revision) {
                return new DeliveryDecision(DeliveryKind::Incompatible, 'subtitle_selection_stale');
            }
            if (!$destination->subtitleRendererSupported) {
                $destination = $destination->withSubtitleBurnIn(true);
            } elseif (in_array($subtitle->codec, self::BITMAP_SUBTITLE_CODECS, true)) {
                // A player that selects tracks in the file renders the source's bitmap subtitle itself;
                // only a delivery that still has to encode the video needs it burned into the picture.
                if ($destination->selectsTracksInFile) {
                    $embeddedBitmapSubtitle = true;
                } else {
                    $destination = $destination->withSubtitleBurnIn(true);
                }
            }
        } elseif ($destination->subtitleBurnIn) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'subtitle_selection_required');
        }
        $source = $this->videos->getSourceMetadata($id, $scope)
            ?? throw new ConflictException('Playback media is unavailable.');
        $defaultAudio = null;
        $selected = null;
        foreach ($source->audioStreams as $stream) {
            if ($defaultAudio === null || (($stream['isDefault'] ?? false) && !($defaultAudio['isDefault'] ?? false))) {
                $defaultAudio = $stream;
            }
            if (
                $destination->audioStreamIndex !== null
                && ($stream['streamIndex'] ?? null) === $destination->audioStreamIndex
            ) {
                $selected = $stream;
            }
        }
        if ($destination->audioStreamIndex === null) {
            $selected = $defaultAudio;
        }
        if ($destination->audioStreamIndex !== null && $selected === null) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'audio_stream_unavailable');
        }
        $media = new DeliverySource(
            $this->container(
                MediaKind::Video,
                $source->containerFormat,
                $source->filename,
                $source->videoCodec,
                array_map(static fn(array $stream): ?string => is_string($stream['codec'] ?? null) ? $stream['codec'] : null, $source->audioStreams),
            ),
            $source->videoCodec,
            $source->videoStreamIndex,
            is_string($selected['codec'] ?? null) ? $selected['codec'] : null,
            is_int($selected['streamIndex'] ?? null) ? $selected['streamIndex'] : null,
            is_int($selected['channels'] ?? null) ? $selected['channels'] : null,
            $source->width,
            $source->height,
            bitDepth: $this->bitDepth($source->pixFmt),
            hdr: $this->hdr($source->colorSpace),
            pixelFormat: $source->pixFmt,
            audioSelectionRequiresRemux: !$destination->selectsTracksInFile
                && $destination->audioStreamIndex !== null
                && $destination->audioStreamIndex !== ($defaultAudio['streamIndex'] ?? null),
            hasSubtitles: $source->hasSubtitles,
            discTitle: $source->discTitle,
            sampleAspectRatio: $source->sampleAspectRatio,
        );
        $choices = $this->qualityChoices->choices($source->width, $source->height, $source->sampleAspectRatio);
        if (
            $embeddedBitmapSubtitle
            && !$destination->subtitleBurnIn
            && $this->compatibility->decide($media, $destination)->kind !== DeliveryKind::Original
        ) {
            // A copy or an encode over HLS cannot carry the file's bitmap subtitle track.
            $destination = $destination->withSubtitleBurnIn(true);
        }

        return $this->decideMedia($owner, $id, $destination, $requestId, $source, $media, $subtitle, $choices, $party)
            ->withSourceQuality($this->playsSourceQuality($media, $destination, $choices));
    }

    public function playsOriginal(VideoSourceMetadata $source, DeliveryDestination $destination): bool
    {
        if ($source->discTitle !== null) {
            return false;
        }
        $audio = $this->defaultAudioStream($source->audioStreams);

        return $this->compatibility->isCompatible(new DeliverySource(
            $this->container(
                MediaKind::Video,
                $source->containerFormat,
                $source->filename,
                $source->videoCodec,
                array_map(static fn(array $stream): ?string => is_string($stream['codec'] ?? null) ? $stream['codec'] : null, $source->audioStreams),
            ),
            $source->videoCodec,
            $source->videoStreamIndex,
            is_string($audio['codec'] ?? null) ? $audio['codec'] : null,
            is_int($audio['streamIndex'] ?? null) ? $audio['streamIndex'] : null,
            is_int($audio['channels'] ?? null) ? $audio['channels'] : null,
            $source->width,
            $source->height,
            bitDepth: $this->bitDepth($source->pixFmt),
            hdr: $this->hdr($source->colorSpace),
            pixelFormat: $source->pixFmt,
        ), $destination);
    }

    /**
     * @param list<array<string, mixed>> $streams
     * @return array<string, mixed>|null
     */
    private function defaultAudioStream(array $streams): ?array
    {
        return array_find($streams, static fn (array $stream): bool => (bool) ($stream['isDefault'] ?? false))
            ?? array_first($streams);
    }

    /**
     * The owner's own libraries without a party, exactly as before parties existed; with one, the
     * party's grant admits the video once those refuse it.
     */
    private function videoScope(Uuid $owner, PublicId $id, ?PublicId $party): LibraryReadScope
    {
        if ($party !== null) {
            return $this->access->videoScope($owner, $id, $party);
        }
        $this->access->assertVideoAccess($owner, $id);

        return $this->scopes->forUser($owner)->getLibraries();
    }

    /**
     * Whether the destination plays the source quality as delivery would serve it now: the original
     * file, a copy, or an encode at the source's frame that the quality policy admits. A copy is only
     * judged, never started.
     *
     * @param list<array{id: string, label: string, width: int, height: int}> $choices
     */
    private function playsSourceQuality(DeliverySource $media, DeliveryDestination $destination, array $choices): bool
    {
        if (!array_any($choices, static fn(array $choice): bool => $choice['id'] === RequestedQuality::SOURCE)) {
            return false;
        }

        return $this->sourceQualityDecision($media, $destination->withQualityTier(RequestedQuality::SOURCE))->kind !== DeliveryKind::Incompatible;
    }

    private function sourceQualityDecision(DeliverySource $media, DeliveryDestination $destination): DeliveryDecision
    {
        $decision = $this->compatibility->decide($media, $destination);
        if (
            $decision->kind === DeliveryKind::Encoded
            && ($media->width === null || $media->height === null || !$this->qualityChoices->encodesSource($media->width, $media->height))
        ) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'requested_quality_unavailable');
        }

        return $decision;
    }

    /** @param list<array{id: string, label: string, width: int, height: int}> $choices */
    private function decideMedia(
        Uuid $owner,
        PublicId $id,
        DeliveryDestination $destination,
        ?string $requestId,
        VideoSourceMetadata $source,
        DeliverySource $media,
        ?VideoSubtitleAsset $subtitle,
        array $choices,
        ?PublicId $party,
    ): DeliveryDecision {
        if (
            $destination->qualityTier !== null
            && !array_any($choices, static fn(array $choice): bool => $choice['id'] === $destination->qualityTier)
        ) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'requested_quality_unavailable');
        }
        $decision = $destination->qualityTier === RequestedQuality::SOURCE
            ? $this->sourceQualityDecision($media, $destination)
            : $this->compatibility->decide($media, $destination);
        if ($decision->kind === DeliveryKind::Encoded) {
            $decision = $decision->withSelection(new DeliverySelection(
                'mp4', $media->videoStreamIndex, $media->audioStreamIndex,
                in_array('hls', $destination->transports, true) || !in_array('dash', $destination->transports, true) ? 'hls' : 'dash',
            ));
        }
        if ($destination->subtitleBurnIn && $decision->kind === DeliveryKind::Encoded) {
            $decision = $decision->withReason('subtitle_burn_in_required');
        }
        if (
            $decision->kind === DeliveryKind::Original
            || ($destination->qualityTier === null
                && ($destination->sourcePlaybackFailed || $destination->audioOffsetMs !== 0))
        ) {
            return $decision;
        }
        if ($decision->reason === 'requested_quality_unavailable') {
            return $decision;
        }
        $artifacts = $media->videoStreamIndex === null ? [] : $this->videoArtifacts->findComplete(
            $owner,
            $source->videoId,
            $source->hash,
            $media->videoStreamIndex,
            $media->audioStreamIndex,
            $destination->audioOffsetMs,
            $destination->subtitleBurnIn ? $destination->selectedSubtitleKey : null,
            $destination->subtitleBurnIn ? $subtitle?->revision : null,
            $destination->subtitleBurnIn ? $destination->subtitleOffsetMs : 0,
        );
        $requestedQuality = $destination->qualityTier === null
            ? null
            : RequestedQuality::fromString($destination->qualityTier)->framing($media->width ?? 0, $media->height ?? 0, $media->sampleAspectRatio);
        foreach ($artifacts as $artifact) {
            if (
                !$this->matchesRequestedQuality($artifact, $requestedQuality, $media)
                || $artifact->selectedSubtitleKey !== ($destination->subtitleBurnIn ? $destination->selectedSubtitleKey : null)
                || $artifact->subtitleRevision !== ($destination->subtitleBurnIn ? $subtitle?->revision : null)
                || $artifact->subtitleOffsetMs !== ($destination->subtitleBurnIn ? $destination->subtitleOffsetMs : 0)
                || $artifact->audioOffsetMs !== $destination->audioOffsetMs
                || $artifact->sourceVideoStreamIndex !== $media->videoStreamIndex
                || $artifact->sourceAudioStreamIndex !== $media->audioStreamIndex
                || $artifact->audioPassthrough !== ($decision->selection->audioPassthrough ?? false)
                || !in_array($artifact->transport, $destination->transports, true)
            ) {
                continue;
            }
            // Audio a copy kept is the source's, which the decision judged against the passthrough codecs.
            $candidate = new DeliverySource(
                $artifact->container,
                $artifact->videoCodec,
                null,
                $artifact->audioPassthrough ? null : $artifact->audioCodec,
                null,
                $artifact->audioPassthrough ? null : $artifact->audioChannels,
                $artifact->width,
                $artifact->height,
                bitDepth: $artifact->bitDepth,
                hdr: $artifact->hdr,
                pixelFormat: $artifact->pixelFormat,
            );
            if ($this->compatibility->isCompatible($candidate, $destination->withSubtitleBurnIn(false))) {
                return new DeliveryDecision(
                    DeliveryKind::Cached,
                    selection: new DeliverySelection(
                        $artifact->container,
                        $artifact->sourceVideoStreamIndex,
                        $artifact->sourceAudioStreamIndex,
                        $artifact->transport,
                    ),
                    url: $artifact->url,
                    artifact: $artifact,
                    reason: $destination->subtitleBurnIn ? 'subtitle_burn_in_required' : null,
                );
            }
        }
        if ($decision->kind === DeliveryKind::Copy && $decision->selection !== null && $requestId !== null) {
            $presentation = $this->copyPresentations->start(new CopyPresentationInput(
                $owner,
                $source->videoId,
                $source->hash,
                $decision->selection->videoStreamIndex,
                $decision->selection->audioStreamIndex,
                $decision->selection->container,
                $source->width,
                $source->height,
                $requestId,
                $source->discTitle,
                // A party's members copy as they encode: under its grant, counted against its slots.
                $party === null ? null : ($this->parties?->grant($owner, $party, $source->videoId) ?? throw new PlaybackMediaUnavailable()),
                $decision->selection->audioPassthrough,
            ));
            $manifest = $decision->selection->transport === 'dash' ? 'manifest.mpd' : 'master.m3u8';
            return new DeliveryDecision(
                DeliveryKind::Copy,
                selection: $decision->selection,
                url: '/api/transcode/' . $id->toString() . '/' . $manifest,
                requestId: $requestId,
                jobId: $presentation->jobId->toString(),
                sessionId: $presentation->sessionId->toString(),
            );
        }
        return $decision;
    }

    private function matchesRequestedQuality(
        CompletedVideoArtifact $artifact,
        ?RequestedQuality $quality,
        DeliverySource $source,
    ): bool {
        if ($quality === null) {
            return true;
        }
        if ($artifact->sourceCopy) {
            return $artifact->qualityTier === 'copy'
                && $quality->keepsSize($artifact->width, $artifact->height)
                && $artifact->height === $source->height
                && $artifact->width === $source->width;
        }

        return $artifact->qualityTier === $quality->id
            && $artifact->width === ($quality->width ?? $source->width)
            && $artifact->height === ($quality->height ?? $source->height);
    }

    /**
     * The name a destination lists for the source's container: the demuxer's name, except
     * inside a family one demuxer reads, where the file extension and the codecs pick the
     * member. A probed format that no container of the kind is read by has no name, so it is
     * never an original.
     *
     * @param list<?string> $audioCodecs
     */
    private function container(MediaKind $kind, ?string $format, string $filename, ?string $videoCodec = null, array $audioCodecs = []): ?string
    {
        $container = MediaContainer::identify($kind, $format, pathinfo($filename, PATHINFO_EXTENSION), $videoCodec, $audioCodecs);

        return match ($container) {
            null => null,
            MediaContainer::Mpeg4, MediaContainer::Mpeg4Audio => 'mp4',
            MediaContainer::QuickTime => 'mov',
            MediaContainer::WebM => 'webm',
            default => $container->demuxer(),
        };
    }

    private function bitDepth(?string $format): ?int
    {
        if ($format === null) {
            return null;
        }
        if (preg_match('/(?:p|gray|gbrp)(9|10|12|14|16)(?:le|be)?$/D', $format, $matches) === 1) {
            return (int) $matches[1];
        }
        return in_array(
            $format,
            [
                'yuv420p',
                'yuv422p',
                'yuv444p',
                'yuvj420p',
                'yuvj422p',
                'yuvj444p',
                'nv12',
                'nv21',
                'rgb24',
                'bgr24',
                'rgba',
                'bgra',
                'gbrp',
                'gray',
            ],
            true,
        ) ? 8 : null;
    }

    /** @param array<string, mixed>|null $colorSpace */
    private function hdr(?array $colorSpace): ?bool
    {
        $transfer = $colorSpace['transfer'] ?? null;
        return !is_string($transfer) || $transfer === 'unknown' || $transfer === 'unspecified' ? null
            : in_array($transfer, ['smpte2084', 'arib-std-b67', 'pq', 'hlg'], true);
    }

    public function track(Uuid $owner, PublicId $id, DeliveryDestination $destination, ?PublicId $party = null): DeliveryDecision
    {
        $this->access->assertTrackAccess($owner, $id, $party);
        $source = $this->streams->getTrackMetadata($id);
        $path = $this->streams->resolveTrackPath($id);
        if ($destination->audioStreamIndex !== null && $source->streamIndex !== $destination->audioStreamIndex) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'audio_stream_unavailable');
        }
        $container = $this->container(MediaKind::Audio, $source->containerFormat, $source->filename);
        $decision = $this->compatibility->decide(new DeliverySource(
            $container,
            null,
            null,
            $source->codec,
            $source->streamIndex,
            $source->channels,
            video: false,
        ), $destination);
        if ($decision->kind === DeliveryKind::Original) {
            return $decision;
        }
        if ($decision->kind === DeliveryKind::Copy) {
            if (
                $source->sourceHash === null
                || $source->streamIndex === null
                || $source->codec !== 'aac'
                || $decision->selection?->container !== 'mp4'
            ) {
                return new DeliveryDecision(DeliveryKind::Incompatible, 'source_stream_metadata_unavailable');
            }
            $cached = $this->audio->findCompleteCopy($id->toString(), $path, $source->sourceHash, $source->streamIndex);
            $url = '/api/stream/original/track?' . http_build_query(['id' => $id->toString(), 'owner' => $owner->toString(),
                'format' => 'aac', 'mode' => 'copy', 'container' => 'mp4', 'index' => $source->streamIndex, 'party' => $party?->toString()]);
            return $cached === null ? $decision->withUrl($url) : new DeliveryDecision(DeliveryKind::Cached, url: $url);
        }
        if (
            $this->policy->permits(MediaOperation::AudioEncode)
            && $this->settings->get(TranscodeSettingDefinitions::ENABLED) !== true
        ) {
            return $decision->kind === DeliveryKind::Encoded
                ? new DeliveryDecision(DeliveryKind::Incompatible, 'audio_transcoding_disabled') : $decision;
        }
        if ($destination->sourcePlaybackFailed) {
            return $decision;
        }
        $bitrate = (int) $this->settings->get(TranscodeSettingDefinitions::MAX_BITRATE) * 1000;
        foreach (AudioRenditionFormat::cases() as $format) {
            $container = match ($format) {
                AudioRenditionFormat::Mp3 => 'mp3', AudioRenditionFormat::Aac => 'aac', AudioRenditionFormat::Opus => 'ogg',
            };
            if (
                $this->compatibility->decide(
                    new DeliverySource(
                        $container,
                        null,
                        null,
                        $format->value,
                        null,
                        $source->channels,
                        video: false,
                    ),
                    $destination,
                )->kind !== DeliveryKind::Original
            ) {
                continue;
            }
            if ($this->audio->findComplete($id->toString(), $path, $format, $bitrate) !== null) {
                return new DeliveryDecision(
                    DeliveryKind::Cached,
                    url: '/api/stream/original/track?' . http_build_query([
                        'id' => $id->toString(),
                        'owner' => $owner->toString(),
                        'format' => $format->value,
                        'bitrate' => $bitrate,
                        // A delivery under a party's grant keeps naming the party, inside the signature.
                        'party' => $party?->toString(),
                    ]),
                );
            }
        }
        return $decision;
    }
}

<?php

declare(strict_types=1);

namespace App\Media\Application\Service;

use App\Media\Application\DTO\DeliveryDecision;
use App\Media\Application\DTO\DeliveryDestination;
use App\Media\Application\DTO\DeliveryKind;
use App\Media\Application\DTO\DeliverySelection;
use App\Media\Application\DTO\DeliverySource;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\DTO\RequestedQuality;
use App\Transcode\Application\Port\MediaExecutionPolicyInterface;

final readonly class DeliveryCompatibility
{
    /** The video codecs a Blu-ray title's copy passes into MP4 unchanged. */
    private const array COPIED_VIDEO_CODECS = ['h264', 'hevc', 'vvc'];
    /** The channels of a copy session's stereo AAC, which a Blu-ray title's audio is converted to. */
    private const int CONVERTED_AUDIO_CHANNELS = 2;
    /** The audio codecs of a Blu-ray title a copy carries into MP4 unchanged for a destination that passes them through. */
    private const array PASSED_THROUGH_AUDIO_CODECS = ['ac3', 'eac3', 'dts', 'truehd'];

    public function __construct(
        private MediaExecutionPolicyInterface $policy,
    ) {}

    public function decide(DeliverySource $source, DeliveryDestination $destination): DeliveryDecision
    {
        if ($destination->qualityTier !== null) {
            $tier = RequestedQuality::fromString($destination->qualityTier)
                ->framing($source->width ?? 0, $source->height ?? 0, $source->sampleAspectRatio);
            if (
                !$source->video
                || $source->width === null
                || $source->height === null
                || !$tier->fitsSource($source->width, $source->height)
                // The source quality never scales, so a destination smaller than the source cannot take it.
                || ($destination->maxWidth !== null && ($tier->width ?? $source->width) > $destination->maxWidth)
                || ($destination->maxHeight !== null && ($tier->height ?? $source->height) > $destination->maxHeight)
            ) {
                return new DeliveryDecision(DeliveryKind::Incompatible, 'requested_quality_unavailable');
            }
            // At the source's own size the source quality and a tier both continue to the original file,
            // a copy, or, where neither plays, an encode at the requested frame.
            if (!$tier->keepsSize($source->width, $source->height)) {
                return new DeliveryDecision(
                    $this->policy->permits(MediaOperation::VideoEncode)
                        ? DeliveryKind::Encoded
                        : DeliveryKind::Incompatible,
                    'requested_quality_requires_encoding',
                );
            }
        }
        if ($destination->audioOffsetMs !== 0) {
            return new DeliveryDecision(
                $source->video
                    && $source->audioStreamIndex !== null
                    && $this->policy->permits(MediaOperation::VideoEncode)
                    ? DeliveryKind::Encoded
                    : DeliveryKind::Incompatible,
                'audio_timing_correction_required',
            );
        }
        if ($destination->sourcePlaybackFailed) {
            return new DeliveryDecision(
                $this->policy->permits($source->video ? MediaOperation::VideoEncode : MediaOperation::AudioEncode)
                    ? DeliveryKind::Encoded
                    : DeliveryKind::Incompatible,
                'browser_rejected_source',
            );
        }
        // Only the Source quality copies a Blu-ray title: a copy lists the whole playlist's keyframes
        // before its first picture, and FFmpeg's seek on the bluray: input can take minutes, neither
        // yet measured on a real disc, so Auto and the tiers keep the encode.
        if (
            $source->discTitle?->format === DiscFormat::Bluray
            && $destination->qualityTier === RequestedQuality::SOURCE
            && $this->videoEncodingReason($source, $destination) === null
        ) {
            return $this->blurayTitle($source, $destination);
        }
        $reason = $this->encodingReason($source, $destination);
        if ($reason !== null) {
            return new DeliveryDecision(
                $this->policy->permits($source->video ? MediaOperation::VideoEncode : MediaOperation::AudioEncode)
                    ? DeliveryKind::Encoded
                    : DeliveryKind::Incompatible,
                $reason,
            );
        }
        if ($source->discTitle !== null) {
            return new DeliveryDecision(
                $this->policy->permits(MediaOperation::VideoEncode) ? DeliveryKind::Encoded : DeliveryKind::Incompatible,
                'disc_title_requires_encoding',
            );
        }
        if (
            !$source->audioSelectionRequiresRemux
            && in_array('file', $destination->transports, true)
            && $source->container !== null
            && in_array($source->container, $destination->containers, true)
        ) {
            return new DeliveryDecision(DeliveryKind::Original);
        }
        if (
            ($source->video && $source->videoStreamIndex === null)
            || ($source->audioCodec !== null && $source->audioStreamIndex === null)
        ) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'source_stream_metadata_unavailable');
        }
        foreach ($destination->containers as $container) {
            if (
                $this->canMux($container, $source)
                && (!$source->video || array_intersect(['hls', 'dash'], $destination->transports) !== [])
                && $this->policy->permits($source->video ? MediaOperation::VideoStreamCopy : MediaOperation::AudioStreamCopy)
            ) {
                $transport = $source->video ? (in_array('hls', $destination->transports, true) ? 'hls' : 'dash') : 'file';
                return new DeliveryDecision(
                    DeliveryKind::Copy,
                    selection: new DeliverySelection(
                        $container,
                        $source->videoStreamIndex,
                        $source->audioStreamIndex,
                        $transport,
                    ),
                );
            }
        }
        return new DeliveryDecision(
            $this->policy->permits($source->video ? MediaOperation::VideoEncode : MediaOperation::AudioEncode)
                ? DeliveryKind::Encoded
                : DeliveryKind::Incompatible,
            'container_unsupported',
        );
    }

    public function isCompatible(DeliverySource $source, DeliveryDestination $destination): bool
    {
        return $this->encodingReason($source, $destination) === null
            && $source->container !== null
            && in_array($source->container, $destination->containers, true);
    }

    /**
     * At the Source quality, a Blu-ray title whose video the destination plays is copied into MP4 over
     * HLS or DASH: its H.264, HEVC or VVC video passes unchanged, and its audio, which a disc never carries
     * as AAC, is converted to the copy session's stereo AAC, or kept where the destination passes its
     * codec through undecoded. Converting runs on a video slot as an encode's audio does, so a
     * server that encodes no video plays no disc title, as the version's source states. Where the
     * destination takes no such copy, the title is encoded.
     */
    private function blurayTitle(DeliverySource $source, DeliveryDestination $destination): DeliveryDecision
    {
        if (!$this->policy->permits(MediaOperation::VideoEncode)) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'disc_title_requires_encoding');
        }
        if ($source->videoStreamIndex === null || ($source->audioCodec !== null && $source->audioStreamIndex === null)) {
            return new DeliveryDecision(DeliveryKind::Incompatible, 'source_stream_metadata_unavailable');
        }
        $passthrough = in_array($source->audioCodec, self::PASSED_THROUGH_AUDIO_CODECS, true)
            && in_array($source->audioCodec, $destination->passthroughAudioCodecs, true);
        $audioReason = match (true) {
            $passthrough => null,
            $source->audioCodec === null || $source->audioCodec === 'aac' => $this->audioEncodingReason($source, $destination),
            default => $this->audioEncodingReason(
                new DeliverySource(null, null, null, 'aac', $source->audioStreamIndex, self::CONVERTED_AUDIO_CHANNELS),
                $destination,
            ),
        };
        if ($audioReason !== null) {
            return new DeliveryDecision(DeliveryKind::Encoded, $audioReason);
        }
        $transports = array_values(array_intersect(['hls', 'dash'], $destination->transports));
        if (
            !in_array($source->videoCodec, self::COPIED_VIDEO_CODECS, true)
            || !in_array('mp4', $destination->containers, true)
            || $transports === []
        ) {
            return new DeliveryDecision(DeliveryKind::Encoded, 'disc_title_requires_encoding');
        }

        return new DeliveryDecision(
            DeliveryKind::Copy,
            selection: new DeliverySelection('mp4', $source->videoStreamIndex, $source->audioStreamIndex, $transports[0], $passthrough),
        );
    }

    private function encodingReason(DeliverySource $source, DeliveryDestination $destination): ?string
    {
        return $this->videoEncodingReason($source, $destination) ?? $this->audioEncodingReason($source, $destination);
    }

    private function videoEncodingReason(DeliverySource $source, DeliveryDestination $destination): ?string
    {
        if ($source->video && ($source->bitDepth === null || $source->hdr === null || $source->pixelFormat === null)) {
            return 'source_color_metadata_unavailable';
        }
        if ($source->video && !in_array($source->pixelFormat, $destination->pixelFormats, true)) {
            return 'video_pixel_format_unsupported';
        }
        if ($source->video && $source->bitDepth > $destination->maxBitDepth) {
            return 'video_bit_depth_unsupported';
        }
        if ($source->video && $source->hdr && !$destination->supportsHdr) {
            return 'video_hdr_unsupported';
        }
        if ($destination->subtitleBurnIn) {
            return 'subtitle_burn_in_required';
        }
        if (
            $source->video
            && ($source->videoCodec === null
            || !in_array(
                $source->videoCodec,
                $destination->videoCodecs,
                true,
            ))
        ) {
            return 'video_codec_unsupported';
        }
        if (
            $source->video && (($destination->maxWidth !== null
            && ($source->width === null
            || $source->width > $destination->maxWidth))
            || ($destination->maxHeight !== null
                && ($source->height === null
                || $source->height > $destination->maxHeight)))
        ) {
            return 'video_dimensions_unsupported';
        }

        return null;
    }

    private function audioEncodingReason(DeliverySource $source, DeliveryDestination $destination): ?string
    {
        if ($source->audioCodec !== null && !in_array($source->audioCodec, $destination->audioCodecs, true)) {
            return 'audio_codec_unsupported';
        }
        if (
            $source->audioCodec !== null && $destination->maxAudioChannels !== null
            && ($source->audioChannels === null || $source->audioChannels > $destination->maxAudioChannels)
        ) {
            return 'audio_channels_unsupported';
        }
        if (!$source->video && $source->audioCodec === null) {
            return 'source_stream_metadata_unavailable';
        }
        return null;
    }

    private function canMux(string $container, DeliverySource $source): bool
    {
        return $container === 'mp4'
            && (!$source->video || in_array($source->videoCodec, ['h264', 'hevc', 'vvc'], true))
            && ($source->audioCodec === null || $source->audioCodec === 'aac');
    }
}

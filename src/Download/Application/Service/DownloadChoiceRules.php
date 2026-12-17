<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\DTO\DownloadChoiceFacts;
use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\RequestedQuality;

/**
 * Decides which download choices a video offers a device, and why each missing one is missing.
 *
 * A converted download is 8-bit SDR unless it keeps the source's HDR, which takes HEVC or AV1 at
 * 10 bits on a device that decodes the codec at 10 bits with the source's transfer function and
 * shows HDR. A ladder tier is the bounding box of the converted frame; the source's own size and
 * the Original are held to the cap and the quality policy as their frame's reference tier.
 */
final readonly class DownloadChoiceRules
{
    private const array MP4_AUDIO_CODECS = ['aac', 'ac3', 'eac3', 'flac', 'opus', 'mp3', 'alac'];

    private const array HDR_CODECS = ['hevc', 'av1'];

    private const int SDR_BIT_DEPTH = 8;

    private const int HDR_BIT_DEPTH = 10;

    private const int DOLBY_VISION_PROFILE_WITHOUT_BASE_LAYER = 5;

    public function choices(DownloadChoiceFacts $facts): DownloadChoiceList
    {
        $converted = $this->convertedRefusal($facts);

        return new DownloadChoiceList(
            $facts->video,
            $this->original($facts),
            $this->resolutions($facts, $converted),
            $this->codecs($facts, $converted),
            $this->audioTracks($facts),
            $this->subtitleTracks($facts),
        );
    }

    private function convertedRefusal(DownloadChoiceFacts $facts): ?DownloadChoiceReason
    {
        return match (true) {
            !$facts->downloadsAllowed => DownloadChoiceReason::DownloadsDisabled,
            $facts->downloadSlots < 1 => DownloadChoiceReason::NoDownloadSlots,
            // No worker records a way to convert a profile 5 picture.
            $facts->dolbyVisionProfile === self::DOLBY_VISION_PROFILE_WITHOUT_BASE_LAYER => DownloadChoiceReason::DolbyVisionProfile,
            default => null,
        };
    }

    private function original(DownloadChoiceFacts $facts): ?DownloadChoiceReason
    {
        $device = $facts->device;

        return match (true) {
            !$facts->downloadsAllowed => DownloadChoiceReason::DownloadsDisabled,
            $facts->discTitle => DownloadChoiceReason::DiscTitle,
            $this->sourceAboveCap($facts) => DownloadChoiceReason::UserCap,
            $facts->dolbyVisionProfile === self::DOLBY_VISION_PROFILE_WITHOUT_BASE_LAYER
                && !$device->decodesDolbyVision(self::DOLBY_VISION_PROFILE_WITHOUT_BASE_LAYER) => DownloadChoiceReason::DolbyVisionProfile,
            $facts->hdr !== null && !$device->showsHdr($facts->videoCodec ?? '', $facts->hdr) => DownloadChoiceReason::DeviceCannotDecode,
            !$facts->originalPlays => DownloadChoiceReason::DeviceCannotDecode,
            default => null,
        };
    }

    /** @return list<array{id: string, width: int, height: int, reason: ?DownloadChoiceReason}> */
    private function resolutions(DownloadChoiceFacts $facts, ?DownloadChoiceReason $converted): array
    {
        $resolutions = [];
        if ($facts->width !== null && $facts->height !== null) {
            $resolutions[] = [
                'id' => RequestedQuality::SOURCE,
                'width' => $facts->width,
                'height' => $facts->height,
                'reason' => $converted ?? $this->frameRefusal($facts, $facts->width, $facts->height, RequestedQuality::referenceTier($facts->width, $facts->height)),
            ];
        }
        foreach (RequestedQuality::TIERS as $name) {
            $tier = RequestedQuality::fromString($name);
            $width = $tier->width ?? 0;
            $height = $tier->height ?? 0;
            $fits = $facts->width !== null && $facts->height !== null && $tier->fitsSource($facts->width, $facts->height);
            $resolutions[] = [
                'id' => $tier->id,
                'width' => $width,
                'height' => $height,
                'reason' => $converted ?? ($fits ? $this->frameRefusal($facts, $width, $height, $tier->id) : DownloadChoiceReason::AboveSource),
            ];
        }

        return $resolutions;
    }

    private function frameRefusal(DownloadChoiceFacts $facts, int $width, int $height, string $tier): ?DownloadChoiceReason
    {
        $destination = $facts->device->destination;

        return match (true) {
            ($destination->maxWidth !== null && $width > $destination->maxWidth)
                || ($destination->maxHeight !== null && $height > $destination->maxHeight) => DownloadChoiceReason::DeviceCannotDecode,
            $this->aboveCap($facts->userCap, $tier) => DownloadChoiceReason::UserCap,
            !in_array($tier, $facts->policyTiers, true) => DownloadChoiceReason::QualityPolicy,
            default => null,
        };
    }

    private function sourceAboveCap(DownloadChoiceFacts $facts): bool
    {
        return $facts->width !== null
            && $facts->height !== null
            && $this->aboveCap($facts->userCap, RequestedQuality::referenceTier($facts->width, $facts->height));
    }

    private function aboveCap(?string $cap, string $tier): bool
    {
        return $cap !== null
            && array_search($tier, RequestedQuality::TIERS, true) > array_search($cap, RequestedQuality::TIERS, true);
    }

    /** @return list<array{codec: string, reason: ?DownloadChoiceReason, rateModes: array<string, ?DownloadChoiceReason>, hdr: array{reason: ?DownloadChoiceReason, rateModes: array<string, ?DownloadChoiceReason>}}> */
    private function codecs(DownloadChoiceFacts $facts, ?DownloadChoiceReason $converted): array
    {
        $codecs = [];
        foreach (DownloadEncoder::CODECS as $codec) {
            $sdr = $converted ?? match (true) {
                !$facts->device->decodes($codec) => DownloadChoiceReason::DeviceCannotDecode,
                !$this->encodes($facts, $codec, self::SDR_BIT_DEPTH) => DownloadChoiceReason::ServerCannotEncode,
                default => null,
            };
            $hdr = $converted ?? match (true) {
                $facts->hdr === null => DownloadChoiceReason::AboveSource,
                !in_array($codec, self::HDR_CODECS, true) => DownloadChoiceReason::ServerCannotEncode,
                !$facts->device->showsHdr($codec, $facts->hdr) => DownloadChoiceReason::DeviceCannotDecode,
                !$this->encodes($facts, $codec, self::HDR_BIT_DEPTH) => DownloadChoiceReason::ServerCannotEncode,
                default => null,
            };
            $codecs[] = [
                'codec' => $codec,
                'reason' => $sdr,
                'rateModes' => $this->rateModes($facts, $codec, self::SDR_BIT_DEPTH, $sdr),
                'hdr' => [
                    'reason' => $hdr,
                    'rateModes' => $this->rateModes($facts, $codec, self::HDR_BIT_DEPTH, $hdr),
                ],
            ];
        }

        return $codecs;
    }

    /** @return array<string, ?DownloadChoiceReason> */
    private function rateModes(DownloadChoiceFacts $facts, string $codec, int $bitDepth, ?DownloadChoiceReason $refused): array
    {
        $modes = [];
        foreach (DownloadRateMode::cases() as $mode) {
            $modes[$mode->value] = $refused
                ?? ($this->encodes($facts, $codec, $bitDepth, $mode) ? null : DownloadChoiceReason::ServerCannotEncode);
        }

        return $modes;
    }

    private function encodes(DownloadChoiceFacts $facts, string $codec, int $bitDepth, ?DownloadRateMode $mode = null): bool
    {
        $modes = $mode === null ? DownloadRateMode::cases() : [$mode];

        return array_any(
            $facts->encoders->encoders ?? [],
            static fn (DownloadEncoder $encoder): bool => $encoder->codec === $codec
                && array_any($modes, static fn (DownloadRateMode $candidate): bool => $encoder->covers($bitDepth, $candidate)),
        );
    }

    /** @return list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool, action: 'copy'|'convert'}> */
    private function audioTracks(DownloadChoiceFacts $facts): array
    {
        $destination = $facts->device->destination;

        return array_map(static fn (array $stream): array => [
            ...$stream,
            'action' => in_array($stream['codec'], self::MP4_AUDIO_CODECS, true)
                && in_array($stream['codec'], $destination->audioCodecs, true)
                && ($destination->maxAudioChannels === null || ($stream['channels'] !== null && $stream['channels'] <= $destination->maxAudioChannels))
                    ? 'copy'
                    : 'convert',
        ], $facts->audioStreams);
    }

    /** @return list<array{key: string, codec: string, language: string, title: string, default: bool, forced: bool, sdh: bool, delivery: 'soft'|'burn_in', reason: ?DownloadChoiceReason}> */
    private function subtitleTracks(DownloadChoiceFacts $facts): array
    {
        return array_map(static fn (array $track): array => [
            'key' => $track['key'],
            'codec' => $track['codec'],
            'language' => $track['language'],
            'title' => $track['title'],
            'default' => $track['default'],
            'forced' => $track['forced'],
            'sdh' => $track['sdh'],
            'delivery' => $track['text'] ? 'soft' : 'burn_in',
            'reason' => $track['text'] ? null : DownloadChoiceReason::ImageSubtitle,
        ], $facts->subtitleTracks);
    }
}

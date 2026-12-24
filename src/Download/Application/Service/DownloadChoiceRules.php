<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\DTO\DownloadChoiceFacts;
use App\Download\Application\DTO\DownloadChoiceList;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Transcode\Application\DTO\DownloadAudio;
use App\Transcode\Application\DTO\DownloadEncoder;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\RequestedQuality;

/**
 * Decides which download choices a video offers a device, and why each missing one is missing.
 *
 * A converted download is 8-bit SDR unless it keeps the source's HDR, which takes HEVC, AV1 or
 * VVC at 10 bits on a device that decodes the codec at 10 bits with the source's transfer function
 * and shows HDR. VVC is Main 10, so its SDR conversion needs the device's 10-bit decode too. A
 * ladder tier is the bounding box of the converted frame; the source's own size and the Original
 * are held to the cap and the quality policy as their frame's reference tier.
 *
 * A Dolby Vision profile 5 picture has no base layer. It is converted only where a media worker
 * records a libplacebo device, which reshapes it to PQ, into the encoders that device feeds, and on
 * lavapipe only up to lavapipe's frame.
 */
final readonly class DownloadChoiceRules
{
    private const array HDR_CODECS = ['hevc', 'av1', 'vvc'];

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
            !$facts->playsWhole => DownloadChoiceReason::ServerCannotEncode,
            self::profile5($facts) && $facts->encoders?->libplaceboDevice() === null => DownloadChoiceReason::DolbyVisionProfile,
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
            self::profile5($facts) && !$device->decodesDolbyVision(self::DOLBY_VISION_PROFILE_WITHOUT_BASE_LAYER) => DownloadChoiceReason::DolbyVisionProfile,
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
            $tier = RequestedQuality::fromString($name)->framing($facts->width ?? 0, $facts->height ?? 0, $facts->sampleAspectRatio);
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
            self::profile5($facts) && !self::reshapes($facts, $width, $height) => DownloadChoiceReason::ServerCannotEncode,
            default => null,
        };
    }

    /** Whether the libplacebo device converts the profile 5 source fitted inside the frame. */
    private static function reshapes(DownloadChoiceFacts $facts, int $width, int $height): bool
    {
        $device = $facts->encoders?->libplaceboDevice();
        if ($device === null || $facts->width === null || $facts->height === null) {
            return false;
        }
        $scale = min(1.0, $width / $facts->width, $height / $facts->height);

        return $device->convertsFrame((int) round($facts->width * $scale), (int) round($facts->height * $scale));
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
                !$facts->device->decodes($codec, DownloadEncoder::outputBitDepth($codec, self::SDR_BIT_DEPTH)) => DownloadChoiceReason::DeviceCannotDecode,
                !$this->encodes($facts, $codec, self::SDR_BIT_DEPTH) => DownloadChoiceReason::ServerCannotEncode,
                default => null,
            };
            $transfer = self::hdr($facts);
            $hdr = $converted ?? match (true) {
                $transfer === null => DownloadChoiceReason::AboveSource,
                !in_array($codec, self::HDR_CODECS, true) => DownloadChoiceReason::ServerCannotEncode,
                !$facts->device->showsHdr($codec, $transfer) => DownloadChoiceReason::DeviceCannotDecode,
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
            $modes[$mode->value] = $refused ?? match (true) {
                !$this->encodes($facts, $codec, $bitDepth, $mode) => DownloadChoiceReason::ServerCannotEncode,
                $mode === DownloadRateMode::Bitrate && ($facts->duration ?? 0.0) <= 0.0 => DownloadChoiceReason::DurationUnknown,
                default => null,
            };
        }

        return $modes;
    }

    private function encodes(DownloadChoiceFacts $facts, string $codec, int $bitDepth, ?DownloadRateMode $mode = null): bool
    {
        $modes = $mode === null ? DownloadRateMode::cases() : [$mode];
        $reshaping = self::profile5($facts) ? $facts->encoders?->libplaceboDevice() : null;
        $bitDepth = DownloadEncoder::outputBitDepth($codec, $bitDepth);

        return array_any(
            $modes,
            static fn (DownloadRateMode $candidate): bool => ($facts->encoders?->covering($codec, $bitDepth, $candidate, $reshaping) ?? []) !== [],
        );
    }

    private static function profile5(DownloadChoiceFacts $facts): bool
    {
        return $facts->dolbyVisionProfile === self::DOLBY_VISION_PROFILE_WITHOUT_BASE_LAYER;
    }

    /** The transfer function of the picture a converted download starts from: a reshaped profile 5 picture is PQ. */
    private static function hdr(DownloadChoiceFacts $facts): ?string
    {
        return $facts->hdr ?? (self::profile5($facts) ? 'pq' : null);
    }

    /** @return list<array{streamIndex: int, codec: ?string, channels: ?int, language: ?string, title: ?string, default: bool, action: 'copy'|'convert'}> */
    private function audioTracks(DownloadChoiceFacts $facts): array
    {
        $destination = $facts->device->destination;

        return array_map(static fn (array $stream): array => [
            ...$stream,
            'action' => in_array($stream['codec'], DownloadAudio::MP4_CODECS, true)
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

<?php

declare(strict_types=1);

namespace App\Transcode\Domain\Service;

use App\Transcode\Domain\ValueObject\EncoderProfile;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\ToneMapMethod;
use App\Transcode\Domain\ValueObject\VideoProbeResult;

final class VideoProcessingRules
{
    /**
     * Maximum GOP size at 30fps with six-second segments.
     * Explicit forced random-access frames also align lower frame rates.
     */
    private const SEGMENT_DURATION = 6.0;
    private const TARGET_FPS = 30;
    private const GOP_SIZE = self::SEGMENT_DURATION * self::TARGET_FPS; // 180

    /**
     * SVT-AV1's VBR caps each GOP, one segment here, at this percentage of the average rate: a tier's
     * peak rate is one and a half times its average rate.
     */
    private const int SVT_GOP_PEAK_PERCENT = 150;

    /**
     * The defined AV1 levels by seq_level_idx (AV1 specification, Annex A): the largest frame in luma
     * samples, its largest width and height, the largest displayed luma sample rate per second, and
     * the Main tier's peak rate in bits per second.
     */
    private const array AV1_LEVELS = [
        0 => [147_456, 2048, 1152, 4_423_680, 1_500_000],
        1 => [278_784, 2816, 1584, 8_363_520, 3_000_000],
        4 => [665_856, 4352, 2448, 19_975_680, 6_000_000],
        5 => [1_065_024, 5504, 3096, 31_950_720, 10_000_000],
        8 => [2_359_296, 6144, 3456, 70_778_880, 12_000_000],
        9 => [2_359_296, 6144, 3456, 141_557_760, 20_000_000],
        12 => [8_912_896, 8192, 4352, 267_386_880, 30_000_000],
        13 => [8_912_896, 8192, 4352, 534_773_760, 40_000_000],
        14 => [8_912_896, 8192, 4352, 1_069_547_520, 60_000_000],
        15 => [8_912_896, 8192, 4352, 1_069_547_520, 60_000_000],
        16 => [35_651_584, 16384, 8704, 1_069_547_520, 60_000_000],
        17 => [35_651_584, 16384, 8704, 2_139_095_040, 100_000_000],
        18 => [35_651_584, 16384, 8704, 4_278_190_080, 160_000_000],
        19 => [35_651_584, 16384, 8704, 4_278_190_080, 160_000_000],
    ];

    /** seq_level_idx 31 places no level constraints on a stream that no defined level holds. */
    private const int AV1_UNCONSTRAINED_LEVEL = 31;

    /**
     * VVC levels by general_level_idc (Rec. ITU-T H.266, Table A.1): the largest picture in luma
     * samples, the largest displayed luma sample rate per second, and the Main tier's peak rate in
     * bits per second.
     */
    private const array VVC_LEVELS = [
        16 => [36_864, 552_960, 128_000],
        32 => [122_880, 3_686_400, 1_500_000],
        35 => [245_760, 7_372_800, 3_000_000],
        48 => [552_960, 16_588_800, 6_000_000],
        51 => [983_040, 33_177_600, 10_000_000],
        64 => [2_228_224, 66_846_720, 12_000_000],
        67 => [2_228_224, 133_693_440, 20_000_000],
        80 => [8_912_896, 267_386_880, 25_000_000],
        83 => [8_912_896, 534_773_760, 40_000_000],
        86 => [8_912_896, 1_069_547_520, 60_000_000],
        96 => [35_651_584, 1_069_547_520, 60_000_000],
        99 => [35_651_584, 2_139_095_040, 120_000_000],
        102 => [35_651_584, 4_278_190_080, 240_000_000],
        105 => [80_216_064, 4_812_963_840, 320_000_000],
    ];

    public static function codecFlags(string $encoder): string
    {
        $forceKeyFrames = sprintf('-force_key_frames "expr:gte(t,n_forced*%d)"', self::SEGMENT_DURATION);

        return match ($encoder) {
            'libx265' => sprintf(
                '-c:v libx265 -forced-idr 1 -tag:v hvc1 -pix_fmt yuv420p -g %1$d -keyint_min %1$d %2$s'
                . ' -x265-params "log-level=error:no-sao=1:no-deblock=1:no-scenecut=1:keyint=%1$d:min-keyint=%1$d"',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'libx264' => sprintf(
                '-c:v libx264 -tag:v avc1 -pix_fmt yuv420p -profile:v high -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'hevc_nvenc' => sprintf(
                '-c:v hevc_nvenc -tag:v hvc1 -pix_fmt yuv420p -profile:v main -preset p4 -spatial-aq 1 -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'h264_nvenc' => sprintf(
                '-c:v h264_nvenc -tag:v avc1 -pix_fmt yuv420p -profile:v high -preset p4 -spatial-aq 1 -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'libsvtav1' => sprintf(
                '-c:v libsvtav1 -pix_fmt yuv420p -preset 6 -g %1$d -keyint_min %1$d %2$s'
                . ' -svtav1-params "fast-decode=1:tune=0:keyint=%1$d:maxsection-pct=%3$d"',
                self::GOP_SIZE,
                $forceKeyFrames,
                self::SVT_GOP_PEAK_PERCENT,
            ),
            // --- New VAAPI encoders ---
            'hevc_vaapi' => sprintf(
                '-c:v hevc_vaapi -tag:v hvc1 -profile:v main -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'h264_vaapi' => sprintf(
                '-c:v h264_vaapi -tag:v avc1 -profile:v high -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            // --- New VideoToolbox encoders ---
            'hevc_videotoolbox' => sprintf(
                '-c:v hevc_videotoolbox -tag:v hvc1 -profile:v main -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'h264_videotoolbox' => sprintf(
                '-c:v h264_videotoolbox -tag:v avc1 -profile:v high -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            // --- New QSV encoders ---
            // Both encode without look-ahead, their default. h264_qsv's look_ahead selects the LA rate
            // control, which ignores the peak rate and buffer; hevc_qsv has no LA mode, only a
            // look-ahead depth for its extended rate control.
            'hevc_qsv' => sprintf(
                '-c:v hevc_qsv -tag:v hvc1 -profile:v main -g %1$d -keyint_min %1$d -look_ahead_depth 0 %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'h264_qsv' => sprintf(
                '-c:v h264_qsv -tag:v avc1 -profile:v high -g %1$d -keyint_min %1$d -look_ahead 0 %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            // --- Software VVC ---
            // libvvenc encodes Main 10 only; POC0IDR and idr_no_radl close every GOP without
            // leading pictures, and IntraPeriod places keyframes on the segment boundary.
            'libvvenc' => sprintf(
                '-c:v libvvenc -tag:v vvc1 -pix_fmt yuv420p10le -preset faster -g %1$d -keyint_min %1$d %2$s'
                . ' -vvenc-params "POC0IDR=1:DecodingRefreshType=idr_no_radl:IntraPeriod=%1$d"',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            // --- New AMF encoders ---
            'hevc_amf' => sprintf(
                '-c:v hevc_amf -tag:v hvc1 -profile:v main -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            'h264_amf' => sprintf(
                '-c:v h264_amf -tag:v avc1 -profile:v high -g %1$d -keyint_min %1$d %2$s',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
            // --- Default fallback ---
            default => sprintf(
                '-c:v libx265 -forced-idr 1 -tag:v hvc1 -pix_fmt yuv420p -g %1$d -keyint_min %1$d %2$s'
                . ' -x265-params "log-level=error:no-sao=1:no-deblock=1:no-scenecut=1:keyint=%1$d:min-keyint=%1$d"',
                self::GOP_SIZE,
                $forceKeyFrames,
            ),
        };
    }

    /**
     * Rate control at the tier's average rate, with its peak rate and buffer where the encoder takes
     * them. SVT-AV1 refuses a peak rate outside capped CRF mode and documents its buffer for CBR mode
     * only, so libsvtav1 encodes VBR at the average rate, and its codec flags cap each GOP at the peak
     * rate.
     */
    public static function rateControlFlags(string $encoder, QualityTier $tier): string
    {
        return match ($encoder) {
            'libsvtav1' => sprintf('-b:v %d', $tier->videoBitrate),
            default => sprintf('-b:v %d -maxrate %d -bufsize %d', $tier->videoBitrate, $tier->maxBitrate, $tier->bufferSize),
        };
    }

    /**
     * The tier a stream encode runs at: a hardware encoder's average rate, peak rate and buffer are the
     * tier's times the bitrate multiplier, rounded; a software encoder keeps the tier's.
     */
    public static function encodedTier(EncoderProfile $profile, QualityTier $tier, float $multiplier): QualityTier
    {
        if (!$profile->isHardware() || $multiplier === 1.0) {
            return $tier;
        }

        return new QualityTier(
            name: $tier->name,
            height: $tier->height,
            width: $tier->width,
            videoBitrate: (int) round($tier->videoBitrate * $multiplier),
            maxBitrate: (int) round($tier->maxBitrate * $multiplier),
            bufferSize: (int) round($tier->bufferSize * $multiplier),
            codec: $tier->codec,
            rfc6381Codec: $tier->rfc6381Codec,
        );
    }

    /**
     * Map an encoder name to the RFC 6381 codec string used in HLS/DASH manifests, for a 16:9 frame
     * of the height. An HEVC encode declares the level the source quality declares for that frame:
     * the level of the tier whose frame holds it, or above the ladder the lowest level that holds
     * its picture and rates. An AV1 encode takes its level from the frame of the tier that holds
     * the frame.
     */
    public static function codecRfc6381(string $encoder, int $height = 1080): string
    {
        $width = intdiv($height * 16 + 8, 9);
        $tier = QualityTier::holding($width, $height);

        return match ($encoder) {
            'libx265', 'hevc_nvenc', 'hevc_vaapi', 'hevc_videotoolbox', 'hevc_qsv', 'hevc_amf' => QualityTier::source($width, $height)->rfc6381Codec,
            'libx264', 'h264_nvenc', 'h264_vaapi', 'h264_videotoolbox', 'h264_qsv', 'h264_amf' => 'avc1.64001f',
            'libsvtav1' => self::av1Codec($tier),
            'libvvenc' => self::vvcCodec($tier, $width, $height),
            default => 'hvc1.1.6.L93.B0',
        };
    }

    /**
     * Main profile, 8-bit, Main tier, at the lowest level that holds the tier's frame at the frame rate
     * an encode is capped to and the tier's peak rate; a frame larger than every defined level takes
     * the unconstrained level.
     */
    private static function av1Codec(QualityTier $tier): string
    {
        $samples = $tier->width * $tier->height;
        $holds = static fn (array $limits): bool => $samples <= $limits[0]
            && $tier->width <= $limits[1]
            && $tier->height <= $limits[2]
            && $samples * self::TARGET_FPS <= $limits[3]
            && $tier->maxBitrate <= $limits[4];

        return sprintf('av01.0.%02dM.08', array_find_key(self::AV1_LEVELS, $holds) ?? self::AV1_UNCONSTRAINED_LEVEL);
    }

    /** Main 10 profile, Main tier, at the lowest level that holds the frame at thirty frames per second and the reference tier's peak rate. */
    private static function vvcCodec(QualityTier $tier, int $width, int $height): string
    {
        $samples = $width * $height;
        $holds = static fn (array $limits): bool => $samples <= $limits[0]
            && max($width, $height) ** 2 <= $limits[0] * 8
            && $samples * self::TARGET_FPS <= $limits[1]
            && $tier->maxBitrate <= $limits[2];
        $level = array_find_key(self::VVC_LEVELS, $holds) ?? 255;

        return sprintf('vvc1.1.L%d.CQA', $level);
    }

    /**
     * Determine the appropriate tone-map method for the given source and target.
     */
    public static function resolveToneMapMethod(VideoProbeResult $probe, QualityTier $tier): ToneMapMethod
    {
        if ($probe->colorSpace === null || !$probe->colorSpace->isHdr()) {
            return ToneMapMethod::None;
        }

        // HEVC main10 profile supports HDR passthrough
        if ($tier->codec === 'hvc1' && str_contains($tier->rfc6381Codec, 'L93')) {
            // Check if we want passthrough — for now default to tone-mapping
            // Future: make this configurable per-session
        }

        return ToneMapMethod::Hable;
    }
}

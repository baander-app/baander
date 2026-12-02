<?php

declare(strict_types=1);

namespace App\Transcode\Domain\Service;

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

    public static function initSegmentFlags(string $encoder): string
    {
        return self::codecFlags($encoder);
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
     * Map an encoder name to the RFC 6381 codec string used in HLS/DASH manifests. An HEVC encode
     * declares the level of the frame's reference tier.
     */
    public static function codecRfc6381(string $encoder, int $height = 1080): string
    {
        return match ($encoder) {
            'libx265', 'hevc_nvenc', 'hevc_vaapi', 'hevc_videotoolbox', 'hevc_qsv', 'hevc_amf' => QualityTier::reference($height)->rfc6381Codec,
            'libx264', 'h264_nvenc', 'h264_vaapi', 'h264_videotoolbox', 'h264_qsv', 'h264_amf' => 'avc1.64001f',
            'libsvtav1' => 'av01.0.05M.08',
            default => 'hvc1.1.6.L93.B0',
        };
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

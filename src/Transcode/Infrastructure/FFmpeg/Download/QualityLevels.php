<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Application\DTO\DownloadRateMode;
use InvalidArgumentException;

/**
 * The quality mode's five levels, from LOWEST to HIGHEST, as each encoder's constant-quality value:
 * the CRF of libx264, libx265 and libsvtav1, the QP of libvvenc, and the constant quantizer a VAAPI
 * encoder takes as `-global_quality`, which counts to 255 for AV1 and to 51 for H.264. A lower value
 * means a higher quality on every scale here.
 *
 * libx264's steps of three around its default CRF 23 define the levels. Each other encoder's mean VMAF
 * over the calibration titles lies within 1.1 points of libx264's at the same level, which
 * scripts/download-calibration measures. Closing that gap at the two highest levels would take
 * libsvtav1 45% and 72% more bits than libx264. An encoder without values makes no quality downloads.
 */
final class QualityLevels
{
    public const int LOWEST = 1;
    public const int LOW = 2;
    public const int STANDARD = 3;
    public const int HIGH = 4;
    public const int HIGHEST = 5;

    /** By encoder, the value of each level from LOWEST to HIGHEST. */
    private const array VALUES = [
        'libx264' => [29, 26, 23, 20, 17],
        'libx265' => [29, 26, 23, 19, 16],
        'libsvtav1' => [44, 36, 28, 20, 15],
        'libvvenc' => [32, 30, 27, 25, 23],
        'h264_vaapi' => [28, 25, 22, 19, 17],
        'av1_vaapi' => [123, 99, 71, 47, 30],
    ];

    /**
     * The rate every chunk of a quality-mode download encodes at. QVBR also takes an average rate,
     * the highest whose peak stays within the pinned codec level.
     *
     * @throws InvalidArgumentException when the level is not one of the five, or the encoder has no quality mode
     */
    public static function rate(DownloadVideo $video, int $level): ChunkRate
    {
        $encoder = $video->encoder;
        $value = self::value($encoder->encoder, $level);
        $control = $encoder->controls[$video->bitDepth][DownloadRateMode::Quality->value]
            ?? throw new InvalidArgumentException(sprintf('%s has no quality mode at %d bits.', $encoder->encoder, $video->bitDepth));
        $cap = $control === 'qvbr' ? ChunkRate::averageWithin(CodecLevel::peakBitrate($encoder->codec, $video->level())) : null;

        return ChunkRate::quality($value, $cap);
    }

    /**
     * An encoder's constant-quality value of a level.
     *
     * @throws InvalidArgumentException when the level is not one of the five, or the encoder makes no downloads
     */
    public static function value(string $encoder, int $level): int
    {
        return self::VALUES[$encoder][$level - 1]
            ?? throw new InvalidArgumentException(sprintf('%s has no quality level %d.', $encoder, $level));
    }
}

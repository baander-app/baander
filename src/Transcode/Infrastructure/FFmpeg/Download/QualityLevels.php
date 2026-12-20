<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/**
 * The quality mode's five levels, from LOWEST to HIGHEST, as each encoder's constant-quality value:
 * the CRF or QP of libx264, libx265, libsvtav1 and libvvenc, and the `-global_quality` a VAAPI encoder passes to
 * its driver's ICQ or QVBR control. A lower value means a higher quality on every scale here.
 *
 * STANDARD is the encoder's documented default: CRF 23, 28 and 35 and QP 32 for the software encoders, and
 * FFmpeg's default quality for each VAAPI encoder, 20 for H.264 and 25 for HEVC and AV1. The other
 * levels step three values apart, five on SVT-AV1's wider scale. NVENC, QSV and AMF make no
 * downloads until they are measured, so they have no levels.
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
        'libx265' => [34, 31, 28, 25, 22],
        'libsvtav1' => [45, 40, 35, 30, 25],
        'libvvenc' => [38, 35, 32, 29, 26],
        'h264_vaapi' => [26, 23, 20, 17, 14],
        'hevc_vaapi' => [31, 28, 25, 22, 19],
        'av1_vaapi' => [31, 28, 25, 22, 19],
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
        $value = self::VALUES[$encoder->encoder][$level - 1]
            ?? throw new InvalidArgumentException(sprintf('%s has no quality level %d.', $encoder->encoder, $level));
        $control = $encoder->controls[$video->bitDepth]['quality']
            ?? throw new InvalidArgumentException(sprintf('%s has no quality mode at %d bits.', $encoder->encoder, $video->bitDepth));
        $cap = $control === 'qvbr' ? ChunkRate::averageWithin(CodecLevel::peakBitrate($encoder->codec, $video->level())) : null;

        return ChunkRate::quality($value, $cap);
    }
}

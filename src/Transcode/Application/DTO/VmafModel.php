<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/**
 * The libvmaf v1 model a download's quality estimate scores with, chosen by the screen the download
 * is watched on: the viewing distance in screen heights the model was trained for, and the display
 * height it assumes. Scores of different models do not compare.
 */
enum VmafModel: string
{
    /** A phone or tablet, watched from five screen heights. */
    case Handheld = 'vmaf_v1.0.16_5d0h';
    /** A laptop, a desktop screen or a 1080p television, watched from three screen heights. */
    case Desktop = 'vmaf_v1.0.16_3d0h';
    /** A 4K television, watched from one and a half screen heights. */
    case Television4k = 'vmaf_v1.0.16_1d5h_2160';

    /** The display height the model assumes, in lines. */
    public function displayHeight(): int
    {
        return $this === self::Television4k ? 2160 : 1080;
    }

    /**
     * The fewest lines and columns the model's SpEED features accept. FFmpeg 8.1 with libvmaf 3.2
     * crashes with a segmentation fault below it for the 5d0h model and fails to score for the
     * others.
     */
    public function smallestSide(): int
    {
        return $this === self::Handheld ? 266 : 160;
    }
}

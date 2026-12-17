<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO;

/** What a download's perceptual quality score compares. The values are stable API codes. */
enum ScoreBasis: string
{
    /** SDR output against the source, an HDR source tone-mapped as the encode tone-maps it. */
    case Sdr = 'sdr';
    /**
     * HDR output and its HDR source, both tone-mapped to SDR the same way: the VMAF models are
     * trained on SDR, so the score approximates how the HDR file looks.
     */
    case SdrApproximation = 'sdr_approximation';
}

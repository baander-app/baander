<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** What an estimate's perceptual quality score compares. The values are stable API codes. */
enum ScoreBasis: string
{
    /** SDR output against its source, an HDR source tone-mapped as the encode tone-maps it. */
    case Sdr = 'sdr';
    /** HDR output and its source, both tone-mapped to SDR the same way, scored by a model trained on SDR. */
    case SdrApproximation = 'sdr_approximation';
}

<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** The step a preparing download is at. The values are stable API codes. */
enum PreparationStage: string
{
    /** Sample encodes that measure a quality-level download without a cached estimate. */
    case Sampling = 'sampling';
    case Audio = 'audio';
    case Video = 'video';
    /** Joining the chunks and verifying the file. */
    case Finishing = 'finishing';
    case Checksum = 'checksum';
}

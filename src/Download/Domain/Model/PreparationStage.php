<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** The step a preparing download is at, in the order the steps run. The values are stable API codes. */
enum PreparationStage: string
{
    /** Sample encodes that measure a quality-level download without a cached estimate. */
    case Sampling = 'sampling';
    case Audio = 'audio';
    case Video = 'video';
    /** Joining the chunks and verifying the file. */
    case Finishing = 'finishing';
    case Checksum = 'checksum';

    /** Whether the step comes after the other one, or is any step when there was none. */
    public function comesAfter(?self $other): bool
    {
        return $other === null || array_search($this, self::cases(), true) > array_search($other, self::cases(), true);
    }
}

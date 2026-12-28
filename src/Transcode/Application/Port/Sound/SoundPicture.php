<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Sound;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A spectrogram: one byte of level per pitch band and moment, row by row, the highest band first.
 * The bands divide 40 Hz to 11 kHz evenly on a logarithmic scale.
 */
#[Exclude]
final readonly class SoundPicture
{
    public const int BANDS = 40;

    /** The columns that half a minute of audio takes. */
    public const int COLUMNS_PER_PART = 512;
    public const int SECONDS_PER_PART = 30;

    public int $columns;

    public function __construct(public string $levels)
    {
        $this->columns = intdiv(strlen($levels), self::BANDS);
        if ($levels === '' || strlen($levels) % self::BANDS !== 0) {
            throw new InvalidArgumentException('A sound picture holds one byte for each band of each column.');
        }
    }
}

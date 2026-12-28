<?php

declare(strict_types=1);

namespace App\Recommendation\Domain\Sound;

use InvalidArgumentException;

/**
 * Describes a spectrogram by 124 numbers: the mean, the deviation and the mean step of twenty
 * cepstral coefficients, which stand for timbre, and the strength of sixteen ranges of slow
 * modulation in four pitch ranges, which stand for rhythm.
 *
 * The picture is taken in parts of half a minute, and the numbers of the parts are averaged.
 */
final class SoundFeatures
{
    public const int COUNT = 3 * self::COEFFICIENTS + self::PITCH_RANGES * 16;

    private const int COEFFICIENTS = 20;
    private const int PITCH_RANGES = 4;
    private const int BANDS_PER_RANGE = 10;

    /** The bounds of the modulation ranges, in cycles per part: 0.03 to 6.7 Hz. */
    private const array MODULATION_BOUNDS = [1, 2, 3, 4, 6, 8, 11, 15, 20, 27, 36, 48, 64, 85, 113, 150, 200];

    /** The frequencies read per modulation range, spread over it. */
    private const int FREQUENCIES_PER_RANGE = 12;

    /** Shorter parts hold too few beats. */
    private const int MIN_COLUMNS = 128;

    /**
     * @param string       $levels       one byte per band and column, row by row, the highest band first
     * @param positive-int $bands
     * @param positive-int $partColumns the columns of half a minute
     *
     * @return list<float>
     *
     * @throws InvalidArgumentException when the picture is too short
     */
    public static function of(string $levels, int $bands, int $partColumns): array
    {
        $columns = intdiv(strlen($levels), $bands);
        if ($columns < self::MIN_COLUMNS) {
            throw new InvalidArgumentException('The sound picture is too short to describe.');
        }
        $sums = array_fill(0, self::COUNT, 0.0);
        $parts = max(1, intdiv($columns, $partColumns));
        $width = min($columns, $partColumns);
        for ($part = 0; $part < $parts; $part++) {
            $rows = [];
            for ($band = 0; $band < $bands; $band++) {
                $rows[] = array_values((array) unpack('C*', substr($levels, $band * $columns + $part * $partColumns, $width)));
            }
            foreach ([...self::timbre($rows), ...self::rhythm($rows, $partColumns)] as $index => $value) {
                $sums[$index] += $value;
            }
        }

        return array_map(static fn (float $sum): float => $sum / $parts, $sums);
    }

    /**
     * @param list<list<int>> $rows
     *
     * @return list<float> the means, then the deviations, then the mean steps from one column to the next
     */
    private static function timbre(array $rows): array
    {
        $bands = count($rows);
        $columns = count($rows[0]);
        $means = $deviations = $steps = [];
        for ($coefficient = 0; $coefficient < self::COEFFICIENTS; $coefficient++) {
            $series = array_fill(0, $columns, 0.0);
            foreach ($rows as $band => $row) {
                $weight = cos(M_PI * $coefficient * ($band + 0.5) / $bands) * sqrt(($coefficient === 0 ? 1 : 2) / $bands);
                foreach ($row as $column => $level) {
                    $series[$column] += $weight * $level;
                }
            }
            $mean = array_sum($series) / $columns;
            $variance = $squaredSteps = 0.0;
            $previous = $series[0];
            foreach ($series as $value) {
                $variance += ($value - $mean) ** 2;
                $squaredSteps += ($value - $previous) ** 2;
                $previous = $value;
            }
            $means[] = $mean;
            $deviations[] = sqrt($variance / $columns);
            $steps[] = sqrt($squaredSteps / $columns);
        }

        return [...$means, ...$deviations, ...$steps];
    }

    /**
     * @param list<list<int>> $rows
     *
     * @return list<float>
     */
    private static function rhythm(array $rows, int $partColumns): array
    {
        $strengths = [];
        foreach (array_chunk($rows, self::BANDS_PER_RANGE) as $range) {
            $envelope = array_map(static fn (int ...$levels): int => array_sum($levels), ...$range);
            $mean = array_sum($envelope) / count($envelope);
            $envelope = array_map(static fn (int $level): float => $level - $mean, $envelope);
            foreach (self::MODULATION_BOUNDS as $index => $from) {
                $to = self::MODULATION_BOUNDS[$index + 1] ?? null;
                if ($to === null) {
                    break;
                }
                $power = 0.0;
                $read = 0;
                for ($cycles = $from; $cycles < $to; $cycles += max(1, intdiv($to - $from, self::FREQUENCIES_PER_RANGE))) {
                    $power += self::power($envelope, 2 * M_PI * $cycles / $partColumns);
                    $read++;
                }
                $strengths[] = log(1 + $power / $read);
            }
        }

        return $strengths;
    }

    /** @param list<float> $series */
    private static function power(array $series, float $step): float
    {
        $real = $imaginary = 0.0;
        foreach ($series as $index => $value) {
            $real += $value * cos($step * $index);
            $imaginary += $value * sin($step * $index);
        }

        return $real ** 2 + $imaginary ** 2;
    }
}

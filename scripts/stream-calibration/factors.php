#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Compares each stream encoder with libx265, from the lines measure.php wrote:
 *
 *   factors.php <results file>...
 *
 * For each tier and title it names the factor at which the encoder reaches the mean VMAF libx265 has at the
 * factor 1 on the same samples, interpolated on the factor's logarithm. Below them stands the encoder's median, rounded to a
 * twentieth, and the factor EncoderProfile holds. A title whose scores all lie above or below the reference
 * counts as less than the smallest or more than the largest factor measured.
 */

use App\Transcode\Domain\ValueObject\EncoderProfile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const REFERENCE = 'libx265';

/**
 * @param non-empty-list<array{factor: float, score: float}> $points ascending factors
 * @return float 0 when every score is above the target, INF when every score is below it
 */
function reaching(array $points, float $target): float
{
    $previous = null;
    foreach ($points as $point) {
        if ($point['score'] >= $target) {
            if ($previous === null) {
                return $point['score'] === $target ? $point['factor'] : 0.0;
            }
            $share = ($target - $previous['score']) / ($point['score'] - $previous['score']);

            return $previous['factor'] * ($point['factor'] / $previous['factor']) ** $share;
        }
        $previous = $point;
    }

    return INF;
}

/** @param non-empty-list<float> $values */
function median(array $values): float
{
    sort($values);
    $middle = intdiv(count($values), 2);

    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
}

$scans = [];
foreach (array_slice($_SERVER['argv'], 1) as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $picture = sprintf(
            '%s %s %dx%ds',
            $row['tier'],
            $row['title'],
            $row['samples'],
            $row['seconds'],
        );
        $scans[$row['encoder']][$picture][] = ['factor' => (float) $row['factor'], 'score' => (float) $row['mean']];
    }
}
$references = [];
foreach ($scans[REFERENCE] ?? [] as $picture => $points) {
    foreach ($points as $point) {
        if ($point['factor'] === 1.0) {
            $references[$picture] = $point['score'];
        }
    }
}
foreach (array_diff_key($scans, [REFERENCE => true]) as $encoder => $pictures) {
    $factors = [];
    foreach (array_intersect_key($pictures, $references) as $picture => $points) {
        usort($points, static fn(array $a, array $b): int => $a['factor'] <=> $b['factor']);
        $factor = $factors[] = reaching($points, $references[$picture]);
        $text = match ($factor) {
            0.0 => 'less than ' . $points[0]['factor'],
            INF => 'more than ' . array_last($points)['factor'],
            default => sprintf('%.2f', $factor),
        };
        printf("%-12s %-32s VMAF %5.1f at %s\n", $encoder, $picture, $references[$picture], $text);
    }
    if ($factors !== []) {
        $median = median($factors);
        printf(
            "%-12s median of %d: %.2f, rounded %.2f; EncoderProfile holds %.2f\n",
            $encoder,
            count($factors),
            $median,
            round($median * 20) / 20,
            EncoderProfile::fromEncoderName($encoder)->streamRateFactor(),
        );
    }
}

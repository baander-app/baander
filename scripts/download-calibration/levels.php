#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Compares each encoder's quality levels with libx264's, from the scans measure.php wrote:
 *
 *   levels.php <results file>...
 *
 * For each encoder and picture size it names the constant-quality value whose mean VMAF over the titles
 * comes closest to libx264's at the level's CRF, then the value QualityLevels holds. Beside each value stand
 * the mean difference in VMAF, the difference of the title that loses the most, and the bits taken relative to
 * libx264's. A value outside a title's scan has no figures. Scores and the logarithm of the bitrate are
 * interpolated between scanned values.
 */

use App\Transcode\Infrastructure\FFmpeg\Download\QualityLevels;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const REFERENCE = 'libx264';

/**
 * @param array<int, float> $curve values by position, ascending positions
 * @return ?float null when the position lies outside the curve
 */
function at(array $curve, float $position): ?float
{
    $previous = null;
    foreach ($curve as $here => $value) {
        if ((float) $here === $position) {
            return $value;
        }
        if ($previous !== null && $here > $position && $previous < $position) {
            return $curve[$previous] + ($value - $curve[$previous]) * ($position - $previous) / ($here - $previous);
        }
        $previous = $here;
    }

    return null;
}

/**
 * @param array<string, array{scores: array<int, float>, bits: array<int, float>}> $titles an encoder's scans
 * @param array<string, array{scores: array<int, float>, bits: array<int, float>}> $references libx264's scans of the same titles
 * @return ?array{value: int, mean: float, worst: float, bits: float} null when a scan does not hold the value or the CRF
 */
function compare(array $titles, array $references, int $value, int $crf): ?array
{
    $scores = $bits = [];
    foreach ($titles as $title => $scan) {
        $score = at($scan['scores'], $value);
        $reference = at($references[$title]['scores'], $crf);
        if ($score === null || $reference === null) {
            return null;
        }
        $scores[] = $score - $reference;
        $bits[] = (float) at($scan['bits'], $value) - (float) at($references[$title]['bits'], $crf);
    }

    return $scores === [] ? null : [
        'value' => $value,
        'mean' => array_sum($scores) / count($scores),
        'worst' => min($scores),
        'bits' => exp(array_sum($bits) / count($bits)) - 1,
    ];
}

/** @param ?array{value: int, mean: float, worst: float, bits: float} $level */
function cell(?array $level): string
{
    return $level === null
        ? 'not scanned'
        : sprintf('%d (mean %+.1f, worst %+.1f, bits %+.0f%%)', $level['value'], $level['mean'], $level['worst'], 100 * $level['bits']);
}

$scans = [];
foreach (array_slice($_SERVER['argv'], 1) as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($row['command'] === 'scan' && isset($row['mean'])) {
            $size = $row['tier'] . ($row['hdr'] ? ' HDR' : '');
            $scans[$row['encoder']][$size][$row['title']]['scores'][$row['value']] = (float) $row['mean'];
            $scans[$row['encoder']][$size][$row['title']]['bits'][$row['value']] = log((float) $row['bitrate']);
        }
    }
}
foreach ($scans as &$sizes) {
    foreach ($sizes as &$titles) {
        foreach ($titles as &$scan) {
            ksort($scan['scores']);
            ksort($scan['bits']);
        }
        unset($scan);
    }
    unset($titles);
}
unset($sizes);

$levels = range(QualityLevels::LOWEST, QualityLevels::HIGHEST);
foreach (array_diff_key($scans, [REFERENCE => true]) as $encoder => $sizes) {
    foreach ($sizes as $size => $titles) {
        $references = $scans[REFERENCE][$size] ?? [];
        $titles = array_intersect_key($titles, $references);
        printf("%s, %s, %d titles\n", $encoder, $size, count($titles));
        $values = $titles
            |> array_values(...)
            |> (static fn(array $curves): array => array_map(static fn(array $scan): array => array_keys($scan['scores']), $curves))
            |> (static fn(array $scanned): array => array_merge(...$scanned));
        foreach ($values === [] ? [] : $levels as $level) {
            $crf = QualityLevels::value(REFERENCE, $level);
            $measured = range(min($values), max($values))
                |> (static fn(array $candidates): array => array_map(static fn(int $value): ?array => compare($titles, $references, $value, $crf), $candidates))
                |> array_filter(...);
            usort($measured, static fn(array $a, array $b): int => abs($a['mean']) <=> abs($b['mean']));
            $held = compare($titles, $references, QualityLevels::value($encoder, $level), $crf);
            printf("  level %d: closest %s; held %s\n", $level, cell($measured[0] ?? null), cell($held));
        }
    }
}

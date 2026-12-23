#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Matches each encoder's constant-quality values to libx264's at the five quality levels, from the
 * scans measure.php wrote:
 *
 *   levels.php <results file>...
 *
 * For each title it interpolates the value that reaches the mean VMAF libx264 has at the level's CRF.
 * A level's value is the mean over the titles, rounded. The second table gives each title's VMAF at
 * the rounded value less libx264's, and the bits it takes relative to libx264's. A title whose scan does
 * not reach the score is left out and counted.
 */
const REFERENCE = 'libx264';
const LEVELS = [29, 26, 23, 20, 17];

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
 * @param array<int, float> $curve scores by value, falling as the value rises
 * @return ?float the value that reaches the score, or null when none does
 */
function reaching(array $curve, float $score): ?float
{
    $previous = null;
    foreach ($curve as $value => $reached) {
        if ($previous !== null && $curve[$previous] >= $score && $reached <= $score && $curve[$previous] > $reached) {
            return $previous + ($curve[$previous] - $score) / ($curve[$previous] - $reached) * ($value - $previous);
        }
        $previous = $value;
    }

    return null;
}

$scores = $bitrates = [];
foreach (array_slice($_SERVER['argv'], 1) as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($row['command'] === 'scan' && isset($row['mean'])) {
            $scan = $row['tier'] . ($row['hdr'] ? ' HDR' : '') . ', ' . $row['title'];
            $scores[$row['encoder']][$scan][$row['value']] = (float) $row['mean'];
            $bitrates[$row['encoder']][$scan][$row['value']] = log((float) $row['bitrate']);
        }
    }
}
foreach ([&$scores, &$bitrates] as &$measured) {
    foreach ($measured as &$scans) {
        array_walk($scans, static fn(array &$curve): bool => ksort($curve));
    }
    unset($scans);
}
unset($measured);

printf("%s's mean VMAF at CRF %s\n", REFERENCE, implode(', ', LEVELS));
foreach ($scores[REFERENCE] ?? [] as $scan => $curve) {
    $means = array_map(static fn(int $crf): string => sprintf('%5.1f', at($curve, $crf) ?? NAN), LEVELS);
    printf("  %-32s %s\n", $scan, implode('  ', $means));
}
foreach (array_diff_key($scores, [REFERENCE => true]) as $encoder => $scans) {
    $scans = array_intersect_key($scans, $scores[REFERENCE] ?? []);
    $chosen = [];
    printf("\n%s\n", $encoder);
    foreach (LEVELS as $index => $crf) {
        $matched = array_filter(array_map(static function (string $scan) use ($scans, $scores, $crf): ?float {
            $score = at($scores[REFERENCE][$scan], $crf);

            return $score === null ? null : reaching($scans[$scan], $score);
        }, array_combine(array_keys($scans), array_keys($scans))), is_float(...));
        $chosen[$index] = $matched === [] ? null : (int) round(array_sum($matched) / count($matched));
        printf(
            "  level %d: %s from %d of %d scans, %s\n",
            $index + 1,
            $chosen[$index] ?? 'none',
            count($matched),
            count($scans),
            implode(' ', array_map(static fn(float $value): string => sprintf('%.1f', $value), $matched)),
        );
    }
    foreach ($scans as $scan => $curve) {
        $cells = array_map(static function (?int $value, int $crf) use ($curve, $scan, $scores, $bitrates, $encoder): string {
            $score = $value === null ? null : at($curve, $value);
            $reference = at($scores[REFERENCE][$scan], $crf);
            if ($score === null || $reference === null) {
                return '            -';
            }
            $bits = exp((float) at($bitrates[$encoder][$scan], (float) $value) - (float) at($bitrates[REFERENCE][$scan], $crf)) - 1;

            return sprintf('%+5.1f (%+4.0f%%)', $score - $reference, 100 * $bits);
        }, $chosen, LEVELS);
        printf("  %-32s %s\n", $scan, implode('  ', $cells));
    }
}

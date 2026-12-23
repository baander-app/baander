#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * dolby-vision-lut.php <rpu.json> <lut.cube>: a lookup table from PQ BT.2020 R'G'B' to the IPT-PQ-c2
 * code values of a Dolby Vision profile 5 base layer, for FFmpeg's lut3d filter. <rpu.json> is what
 * `dovi_tool info --frame 0` prints for an RPU with identity reshaping. The conversion is the one of
 * docker/ffmpeg/dolby-vision/profile5-picture.php. The table writes I, P and T as green, blue and red,
 * the planes a 4:4:4 YCbCr picture has in that order.
 */
const POINTS = 65;
const M1 = 2610 / 16384;
const M2 = 2523 / 4096 * 128;
const C1 = 3424 / 4096;
const C2 = 2413 / 4096 * 32;
const C3 = 2392 / 4096 * 32;
/** libplacebo's fixed LMS to BT.2020 RGB matrix for Dolby Vision. */
const LMS_TO_BT2020 = [[3.06441879, -2.16597676, 0.10155818], [-0.65612108, 1.78554118, -0.12943749], [0.01736321, -0.04725154, 1.03004253]];

$linear = static function (float $signal): float {
    $p = $signal ** (1 / M2);

    return (max($p - C1, 0.0) / (C2 - C3 * $p)) ** (1 / M1);
};
$signal = static function (float $linear): float {
    $y = max($linear, 0.0) ** M1;

    return ((C1 + C2 * $y) / (1 + C3 * $y)) ** M2;
};
$apply = static fn(array $m, array $v): array => array_map(static fn(array $row): float => $row[0] * $v[0] + $row[1] * $v[1] + $row[2] * $v[2], $m);
$transpose = static fn(array $m): array => array_map(null, ...$m);
$multiply = static fn(array $a, array $b): array => $transpose($b)
    |> (static fn(array $columns): array => array_map(static fn(array $column): array => $apply($a, $column), $columns))
    |> $transpose;
$invert = static function (array $m): array {
    [[$a, $b, $c], [$d, $e, $f], [$g, $h, $i]] = $m;
    $det = $a * ($e * $i - $f * $h) - $b * ($d * $i - $f * $g) + $c * ($d * $h - $e * $g);

    return array_map(static fn(array $row): array => array_map(static fn(float $value): float => $value / $det, $row), [
        [$e * $i - $f * $h, $c * $h - $b * $i, $b * $f - $c * $e],
        [$f * $g - $d * $i, $a * $i - $c * $g, $c * $d - $a * $f],
        [$d * $h - $e * $g, $b * $g - $a * $h, $a * $e - $b * $d],
    ]);
};

[, $metadata, $table] = $_SERVER['argv'];
$dm = json_decode((string) file_get_contents($metadata), true, flags: JSON_THROW_ON_ERROR)['vdr_dm_data'];
$matrix = static fn(string $name, int $denominator): array => range(0, 8)
    |> (static fn(array $indexes): array => array_map(static fn(int $index): float => $dm[$name . $index] / $denominator, $indexes))
    |> (static fn(array $values): array => array_chunk($values, 3));
$lms = $matrix('rgb_to_lms_coef', 1 << 14)
    |> (static fn(array $coefficients): array => $multiply(LMS_TO_BT2020, $coefficients))
    |> $invert;
$ipt = $invert($matrix('ycc_to_rgb_coef', 1 << 13));
$offset = array_map(static fn(int $index): float => $dm['ycc_to_rgb_offset' . $index] / (1 << 28), [0, 1, 2]);

$lines = ['LUT_3D_SIZE ' . POINTS];
foreach (range(0, POINTS - 1) as $blue) {
    foreach (range(0, POINTS - 1) as $green) {
        foreach (range(0, POINTS - 1) as $red) {
            $light = array_map(static fn(int $step): float => $linear($step / (POINTS - 1)), [$red, $green, $blue]);
            $encoded = array_map($signal, $apply($lms, $light));
            $planes = $apply($ipt, $encoded);
            // A code value is the plane's share of 1024, and the table's 1.0 is code 1023.
            $codes = array_map(static fn(float $value, float $from): float => min(1.0, max(0.0, ($value + $from) * 1024 / 1023)), $planes, $offset);
            $lines[] = sprintf('%.6f %.6f %.6f', $codes[2], $codes[0], $codes[1]);
        }
    }
}
file_put_contents($table, implode("\n", $lines) . "\n");

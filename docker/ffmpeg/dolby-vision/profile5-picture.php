#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Writes the known-answer pair for the Dolby Vision profile 5 test.
 *
 *     profile5-picture.php <rpu.json> <width> <height> <frames> <reference.yuv> <ipt.yuv>
 *
 * <rpu.json> is `dovi_tool info --frame 0` of the generated RPU. The original picture is a set of
 * smooth PQ BT.2020 gradients. reference.yuv holds it as limited-range BT.2020
 * non-constant-luminance YCbCr; ipt.yuv holds the same picture converted to IPT-PQ-c2 with the
 * matrices the RPU declares, as full-range code values that its identity reshaping leaves
 * unchanged. Both are 10-bit 4:2:0 (yuv420p10le), one picture repeated for every frame.
 *
 * The conversion inverts libplacebo's Dolby Vision decode: x = code / 2^bl_bit_depth,
 * L'M'S' = ycc_to_rgb * (x - ycc_to_rgb_offset), LMS = PQ EOTF(L'M'S'),
 * RGB = HPE LMS-to-BT.2020 * rgb_to_lms * LMS. A decoder that reshapes correctly therefore gives
 * back the reference picture. Code values round half to even.
 */

const USAGE = 'Usage: profile5-picture.php <rpu.json> <width> <height> <frames> <reference.yuv> <ipt.yuv>';

const M1 = 2610 / 16384;
const M2 = 2523 / 4096 * 128;
const C1 = 3424 / 4096;
const C2 = 2413 / 4096 * 32;
const C3 = 2392 / 4096 * 32;

/** libplacebo's fixed HPE LMS to BT.2020 RGB matrix for Dolby Vision. */
const LMS_TO_BT2020 = [
    [3.06441879, -2.16597676, 0.10155818],
    [-0.65612108, 1.78554118, -0.12943749],
    [0.01736321, -0.04725154, 1.03004253],
];

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function positiveInteger(string $value): int
{
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: fail(USAGE);
}

function pqEotf(float $signal): float
{
    $p = max($signal, 0.0) ** (1 / M2);

    return (max($p - C1, 0.0) / (C2 - C3 * $p)) ** (1 / M1);
}

function pqInverseEotf(float $linear): float
{
    $y = max($linear, 0.0) ** M1;

    return ((C1 + C2 * $y) / (1 + C3 * $y)) ** M2;
}

/**
 * @param list<list<float>> $a
 * @param list<list<float>> $b
 * @return list<list<float>>
 */
function multiply(array $a, array $b): array
{
    return array_map(
        static fn(array $row): array => array_map(
            static fn(int $j): float => $row[0] * $b[0][$j] + $row[1] * $b[1][$j] + $row[2] * $b[2][$j],
            [0, 1, 2],
        ),
        $a,
    );
}

/**
 * @param list<list<float>> $m
 * @return list<list<float>>
 */
function invert(array $m): array
{
    [[$a, $b, $c], [$d, $e, $f], [$g, $h, $i]] = $m;
    $det = $a * ($e * $i - $f * $h) - $b * ($d * $i - $f * $g) + $c * ($d * $h - $e * $g);

    return [
        [($e * $i - $f * $h) / $det, ($c * $h - $b * $i) / $det, ($b * $f - $c * $e) / $det],
        [($f * $g - $d * $i) / $det, ($a * $i - $c * $g) / $det, ($c * $d - $a * $f) / $det],
        [($d * $h - $e * $g) / $det, ($b * $g - $a * $h) / $det, ($a * $e - $b * $d) / $det],
    ];
}

/**
 * @param list<list<float>> $m
 * @param list<float> $v
 * @return list<float>
 */
function apply(array $m, array $v): array
{
    return array_map(static fn(array $row): float => $row[0] * $v[0] + $row[1] * $v[1] + $row[2] * $v[2], $m);
}

/**
 * The RPU's nine coefficients named prefix0 to prefix8, row by row, as fractions of the denominator.
 *
 * @param array<string, int> $dm
 * @return list<list<float>>
 */
function coefficients(array $dm, string $prefix, int $denominator): array
{
    $values = array_map(static fn(int $i): float => $dm[$prefix . $i] / $denominator, range(0, 8));

    return array_chunk($values, 3);
}

/**
 * PQ-coded BT.2020 R'G'B' at (u, v) in [0, 1]^2, between about 0.3 and 900 nits.
 *
 * @return list<float>
 */
function original(float $u, float $v): array
{
    return [0.1 + 0.6 * $u, 0.1 + 0.6 * $v, 0.1 + 0.6 * (1 - $u) * (1 - $v)];
}

/**
 * The mean of each 2x2 block.
 *
 * @param list<list<float>> $plane
 * @return list<list<float>>
 */
function subsample(array $plane): array
{
    $rows = [];
    foreach (array_chunk($plane, 2) as [$top, $bottom]) {
        $row = [];
        for ($x = 0; $x < count($top); $x += 2) {
            $row[] = ($top[$x] + $top[$x + 1] + $bottom[$x] + $bottom[$x + 1]) / 4;
        }
        $rows[] = $row;
    }

    return $rows;
}

function code(float $value, int $scale, int $offset, int $maximum): int
{
    $rounded = (int) round($offset + $scale * $value, 0, RoundingMode::HalfEven);

    return min(max($rounded, 0), $maximum);
}

/**
 * The plane's code values as 16-bit little-endian words, row by row.
 *
 * @param list<list<float>> $plane
 */
function planeBytes(array $plane, int $scale, int $offset, int $maximum): string
{
    $bytes = '';
    foreach ($plane as $row) {
        $codes = array_map(static fn(float $value): int => code($value, $scale, $offset, $maximum), $row);
        $bytes .= pack('v*', ...$codes);
    }

    return $bytes;
}

$arguments = array_slice($_SERVER['argv'], 1);
if (count($arguments) !== 6) {
    fail(USAGE);
}
[$rpuPath, $width, $height, $frames, $referencePath, $iptPath] = $arguments;
[$width, $height, $frames] = array_map(positiveInteger(...), [$width, $height, $frames]);

$rpu = json_decode(file_get_contents($rpuPath) ?: fail('Cannot read ' . $rpuPath . '.'), true, flags: JSON_THROW_ON_ERROR);
$header = $rpu['header'];
$dm = $rpu['vdr_dm_data'];
if ($rpu['dovi_profile'] !== 5 || !$header['disable_residual_flag']) {
    fail('expected a profile 5 RPU without residual');
}
foreach ($rpu['rpu_data_mapping']['curves'] as $curve) {
    if ($curve['mapping_idc'] !== 'Polynomial' || $curve['poly_coef_int'] !== [[0, 1]] || $curve['poly_coef'] !== [[0, 0]]) {
        fail('expected identity reshaping on every component');
    }
}
$blDepth = $header['bl_bit_depth_minus8'] + 8;
if ($blDepth !== 10) {
    fail('expected a 10-bit base layer');
}

$yccToLms = coefficients($dm, 'ycc_to_rgb_coef', 1 << 13);
$offset = array_map(static fn(int $i): float => $dm['ycc_to_rgb_offset' . $i] / (1 << 28), [0, 1, 2]);
$rgbToLms = coefficients($dm, 'rgb_to_lms_coef', 1 << 14);
$rgbFromLms = invert(multiply(LMS_TO_BT2020, $rgbToLms));
$iptFromLms = invert($yccToLms);
$full = 1 << $blDepth;

$planes = array_fill_keys(['y', 'cb', 'cr', 'i', 'p', 't'], []);
for ($y = 0; $y < $height; ++$y) {
    for ($x = 0; $x < $width; ++$x) {
        $rgb = original($x / ($width - 1), $y / ($height - 1));
        $luma = 0.2627 * $rgb[0] + 0.6780 * $rgb[1] + 0.0593 * $rgb[2];
        $planes['y'][$y][$x] = $luma;
        $planes['cb'][$y][$x] = ($rgb[2] - $luma) / 1.8814;
        $planes['cr'][$y][$x] = ($rgb[0] - $luma) / 1.4746;
        $lms = apply($rgbFromLms, array_map(pqEotf(...), $rgb));
        $ipt = apply($iptFromLms, array_map(pqInverseEotf(...), $lms));
        $planes['i'][$y][$x] = $ipt[0] + $offset[0];
        $planes['p'][$y][$x] = $ipt[1] + $offset[1];
        $planes['t'][$y][$x] = $ipt[2] + $offset[2];
    }
}

$reference = planeBytes($planes['y'], 876, 64, 1023)
    . planeBytes(subsample($planes['cb']), 896, 512, 1023)
    . planeBytes(subsample($planes['cr']), 896, 512, 1023);
$ipt = planeBytes($planes['i'], $full, 0, $full - 1)
    . planeBytes(subsample($planes['p']), $full, 0, $full - 1)
    . planeBytes(subsample($planes['t']), $full, 0, $full - 1);
foreach ([[$referencePath, $reference], [$iptPath, $ipt]] as [$path, $picture]) {
    if (file_put_contents($path, str_repeat($picture, $frames)) === false) {
        fail('Cannot write ' . $path . '.');
    }
}

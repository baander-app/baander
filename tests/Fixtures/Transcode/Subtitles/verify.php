#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\IndentedJson;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

const VERIFY_USAGE = 'Usage: php tests/Fixtures/Transcode/Subtitles/verify.php [DIRECTORY]' . "\n"
    . 'Verifies decoded subtitle masks, timing, attachment use and fixture metadata; DIRECTORY defaults to media/.' . "\n";
const VERIFY_WIDTH = 640;
const VERIFY_HEIGHT = 360;

function verifyCheck(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function verifyFrame(EngineExecutor $executor, string $media, string $graph, float $second): string
{
    $result = $executor->run(new ProcessSpec(['ffmpeg', '-v', 'error', '-i', $media, '-filter_complex', $graph,
        '-ss', (string) $second, '-frames:v', '1', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']));
    verifyCheck($result->stderr === '', $result->stderr);
    verifyCheck(strlen($result->stdout) === VERIFY_WIDTH * VERIFY_HEIGHT * 3, 'Missing decoded video frame');
    return $result->stdout;
}

/** @return array<int, true> Pixel indexes (y * width + x) of the named colour. */
function verifyMask(string $data, string $color): array
{
    $mask = [];
    for ($pixel = 0; $pixel < VERIFY_WIDTH * VERIFY_HEIGHT; $pixel++) {
        $red = ord($data[3 * $pixel]);
        $green = ord($data[3 * $pixel + 1]);
        $blue = ord($data[3 * $pixel + 2]);
        $matches = match ($color) {
            'white' => $red > 180 && $green > 180 && $blue > 180,
            'yellow' => $red > 180 && $green > 180 && $blue < 100,
            'green' => $red < 100 && $green > 180 && $blue < 100,
            'cyan' => $red < 100 && $green > 180 && $blue > 180,
            default => throw new InvalidArgumentException('Unknown colour ' . $color . '.'),
        };
        if ($matches) {
            $mask[$pixel] = true;
        }
    }
    return $mask;
}

/**
 * @param list<int> $widths
 * @return array<int, true>
 */
function verifyExpected(array $widths, int $band): array
{
    $mask = [];
    foreach ($widths as $index => $width) {
        for ($y = 54 + $index * $band; $y < 54 + ($index + 1) * $band; $y++) {
            for ($x = 64; $x < 64 + $width; $x++) {
                $mask[$y * VERIFY_WIDTH + $x] = true;
            }
        }
    }
    return $mask;
}

/**
 * @param array<int, true> $actual
 * @param array<int, true> $target
 */
function verifySimilarity(array $actual, array $target): float
{
    return count(array_intersect_key($actual, $target)) / max(1, count($actual + $target));
}

/** @return array<mixed> */
function verifyJson(string $json): array
{
    $value = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    verifyCheck(is_array($value), 'Expected a JSON object.');
    return $value;
}

function verify(EngineExecutor $executor, string $root): void
{
    $media = $root . '/qualification.mkv';
    $inventory = verifyJson(file_get_contents($root . '/inventory.json') ?: throw new RuntimeException('Cannot read the inventory.'));
    foreach ($inventory['files'] as $name => $details) {
        verifyCheck(hash_file('xxh3', $root . '/' . $name) === ($details['xxh3'] ?? null), $name);
    }
    $packets = verifyJson($executor->run(new ProcessSpec(['ffprobe', '-v', 'error', '-select_streams', '2', '-show_packets', '-of', 'json', $media]))->stdout)['packets'];
    $windows = array_map(static fn(array $packet): array => [(float) $packet['pts_time'], (float) $packet['duration_time']], $packets);
    verifyCheck($windows === [[1.0, 2.0], [5.0, 2.0]], 'Native cue windows: ' . json_encode($windows));
    verifyCheck($inventory['files']['qualification.mp4']['probe']['streams'][2]['codec_name'] === 'mov_text', 'The MP4 subtitle track is not mov_text.');
    $codecs = array_column($inventory['files']['qualification.mkv']['probe']['streams'], 'codec_name');
    verifyCheck($codecs === ['h264', 'aac', 'subrip', 'ass', 'ass', 'webvtt', 'hdmv_pgs_subtitle', 'dvd_subtitle', 'ttf'], 'MKV streams: ' . implode(', ', $codecs));
    $bitmap = verifyExpected([32, 64, 96], 16);
    $glyph = verifyExpected([18, 36, 54], 16);
    $results = [];
    foreach ([
        ['PGS', '[0:v][0:s:4]overlay', 'white', $bitmap],
        ['VobSub', '[0:v][0:s:5]overlay', 'cyan', $bitmap],
        ['ASS', 'subtitles=' . $media . ':si=1', 'yellow', $glyph],
        ['SSA', 'subtitles=' . $media . ':si=2', 'green', $glyph],
    ] as [$name, $graph, $color, $target]) {
        foreach ([0.5, 1.5, 2.5, 3.5, 4.5, 5.5, 6.5, 7.5] as $second) {
            $actual = verifyMask(verifyFrame($executor, $media, $graph, $second), $color);
            $visible = ($second >= 1 && $second < 3) || ($second >= 5 && $second < 7);
            if ($visible) {
                $similarity = verifySimilarity($actual, $target);
                $message = sprintf('%s at %s s: %d pixels, similarity %F', $name, $second, count($actual), $similarity);
                verifyCheck($similarity > 0.90, $message);
            } else {
                verifyCheck($actual === [], sprintf('%s at %s s: Cue did not clear', $name, $second));
            }
        }
        $results[] = ['format' => $name, 'samples' => 8, 'maskTolerance' => 'intersection/union > 0.90'];
    }
    $missingFont = verifyMask(verifyFrame($executor, $media, 'subtitles=' . $root . '/qualification.en.sdh.ass', 1.5), 'yellow');
    verifyCheck(verifySimilarity($missingFont, $glyph) < 0.5, 'Missing-font negative control unexpectedly passed');
    $wrongTrack = verifyMask(verifyFrame($executor, $media, 'subtitles=' . $media . ':si=0', 1.5), 'yellow');
    verifyCheck(verifySimilarity($wrongTrack, $glyph) < 0.5, 'Wrong-track negative control unexpectedly passed');
    $version = strtok($executor->run(new ProcessSpec(['ffmpeg', '-version']))->stdout, "\n");
    echo IndentedJson::encode([
        'checks' => $results,
        'nativeCueWindows' => [[1, 3], [5, 7]],
        'mp4Codec' => 'mov_text',
        'negativeControls' => ['attachment omitted', 'wrong track'],
        'ffmpeg' => $version === false ? '' : $version,
    ]), "\n";
}

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['directory?']);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . VERIFY_USAGE);
    exit(2);
}
$executor = null;
try {
    Requirements::check();
    $directory = $options['directory'] ?? __DIR__ . '/media';
    $executor = new EngineExecutor(new ExecutionContext(getenv()));
    verify($executor, realpath((string) $directory) ?: throw new RuntimeException('Cannot resolve ' . $directory . '.'));
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $executor?->close();
}
exit($status);

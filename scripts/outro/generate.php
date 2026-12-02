#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\IndentedJson;
use Baander\DevQualification\Fixtures\Media\Pcg64;
use Baander\DevQualification\Fixtures\Media\SyntheticMelody;
use Baander\DevQualification\Fixtures\Media\WaveFile;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const OUTRO_USAGE = 'Usage: php scripts/outro/generate.php OUTPUT [--ffmpeg PATH] [--variant 1|2]' . "\n"
    . 'Generates original video, frozen visual credit labels, and separate season splits.' . "\n";
const OUTRO_RATE = SyntheticMelody::RATE;

function outroMusic(int $seed, int $seconds): string
{
    $notes = new Pcg64($seed)->choices(SyntheticMelody::NOTES, $seconds * 4 + 1);
    return SyntheticMelody::pcm($notes, $seconds);
}

/**
 * Case name, first visual credit second, acoustic onset second, end-credit chapter, duration.
 * The first visual credit and the acoustic onset are independent labels.
 *
 * @return non-empty-list<array{string, ?int, int, bool, int}>
 */
function outroSpecs(int $variant): array
{
    $specs = [
        ['reference-a', 70, 70, true, 125],
        ['reference-b', 80, 80, true, 125],
        ['chapterless', 90, 90, false, 125],
        ['opening-theme', 95, 95, false, 135],
        ['music-over-dialogue', 105, 90, false, 135],
        ['no-credits', null, 90, false, 125],
        ['post-credits-scene', 60, 60, false, 125],
        ['alternate-edition', 85, 85, false, 125],
        ['shared-owned', 70, 70, true, 200],
        ['shared-unowned', 70, 70, false, 200],
    ];
    if ($variant === 2) {
        foreach (['generic-title-card', 'upper-left-card', 'subtitle-scene', 'bright-object'] as $name) {
            $specs[] = [$name, null, 90, false, 135];
        }
    }
    return $specs;
}

/** @param list<array{int, int, string}> $chapters */
function outroMetadata(array $chapters): string
{
    $metadata = ";FFMETADATA1\n";
    foreach ($chapters as [$start, $end, $title]) {
        $metadata .= sprintf("[CHAPTER]\nTIMEBASE=1/1000\nSTART=%d\nEND=%d\ntitle=%s\n", $start * 1000, $end * 1000, $title);
    }
    return $metadata;
}

/**
 * @param list<array{int, int}> $intervals
 * @return list<string>
 */
function outroFilters(string $name, int $variant, int $acoustic, array $intervals): array
{
    $filters = ["drawtext=text='SCENE':fontcolor=white:fontsize=22:x=10:y=10"];
    foreach ($intervals as [$start, $end]) {
        $condition = "gte(t,$start)*lt(t,$end)";
        $filters[] = "drawbox=x=0:y=0:w=iw:h=ih:color=black:t=fill:enable='$condition'";
        $filters[] = "drawtext=text='END CREDITS':fontcolor=white:fontsize=22:x=(w-tw)/2:y=(h-th)/2:enable='$condition'";
        if ($variant === 2) {
            foreach ([['CAST AND CREW', 40], ['ACTOR ONE AS CHARACTER', 120], ['DIRECTED BY ORIGINAL FIXTURE', 145]] as [$text, $y]) {
                $filters[] = "drawtext=text='$text':fontcolor=white:fontsize=12:x=(w-tw)/2:y=$y:enable='$condition'";
            }
        }
    }
    $condition = sprintf('gte(t,%d)*lt(t,%d)', $acoustic, $acoustic + 30);
    if (in_array($name, ['generic-title-card', 'upper-left-card', 'bright-object'], true)) {
        $filters[] = "drawbox=x=0:y=0:w=iw:h=ih:color=black:t=fill:enable='$condition'";
        if ($name === 'bright-object') {
            $filters[] = "drawbox=x=145:y=75:w=30:h=30:color=white:t=fill:enable='$condition'";
        } else {
            $position = $name === 'generic-title-card' ? 'x=(w-tw)/2:y=(h-th)/2' : 'x=10:y=10';
            $filters[] = "drawtext=text='EPISODE TITLE':fontcolor=white:fontsize=22:$position:enable='$condition'";
        }
    }
    if ($name === 'subtitle-scene') {
        $filters[] = "drawtext=text='Ordinary dialogue':fontcolor=white:fontsize=16:x=(w-tw)/2:y=h-25:enable='$condition'";
    }
    return $filters;
}

function outroWrite(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot write ' . $path . '.');
    }
}

function outroGenerate(EngineExecutor $executor, string $output, string $ffmpeg, int $variant): void
{
    $rows = [];
    $seeds = $variant === 1 ? ['development' => 104729, 'held-out' => 7919] : ['development' => 15485863, 'held-out' => 32452843];
    $version = $variant === 1 ? 'synthetic-outro-v1' : 'synthetic-outro-visual-v2';
    foreach ($seeds as $split => $seed) {
        $theme = outroMusic($seed, 30);
        foreach (outroSpecs($variant) as $index => [$name, $credit, $acoustic, $chapter, $duration]) {
            $number = $index + 1;
            $shared = str_starts_with($name, 'shared-');
            $shift = $variant === 2 ? new Pcg64($seed + $number)->integer(-8, 9) : 0;
            $acoustic += $shift;
            $credit = $credit === null ? null : $credit + $shift;
            $duration += $variant === 2 ? 15 : 0;
            $identity = $split . '-' . $name;
            $audio = SyntheticMelody::overwrite(outroMusic($seed + 100 + $number, $duration), $theme, $acoustic);
            $intervals = $credit === null ? [] : [[$credit, $credit + ($name === 'post-credits-scene' ? 20 : 30)]];
            $chapters = $chapter && !$shared && $credit !== null ? [[$credit, $credit + 30, 'End Credits']] : [];
            if ($name === 'opening-theme') {
                $audio = SyntheticMelody::overwrite($audio, $theme, 10);
            }
            if ($shared && $credit !== null) {
                $second = 170 + $shift;
                $audio = SyntheticMelody::overwrite($audio, $theme, $second);
                $intervals[] = [$second, $second + 30];
                if ($chapter) {
                    $chapters = [[0, 100, 'S01E09'], [$credit, min($credit + 30, 100), 'End Credits'], [100, $duration, 'S01E10'], [$second, $second + 30, 'End Credits']];
                }
            }
            $wav = $output . '/' . $identity . '.wav';
            WaveFile::writeMono16($wav, OUTRO_RATE, $audio);
            $metadata = $output . '/' . $identity . '.ffmetadata';
            outroWrite($metadata, outroMetadata($chapters));
            $container = $output . '/' . $identity . '.mkv';
            $executor->run(new ProcessSpec([
                $ffmpeg, '-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=navy:s=320x180:r=10:d=' . $duration,
                '-i', $wav, '-i', $metadata, '-map', '0:v', '-map', '1:a', '-map_metadata', '2', '-map_chapters', '2',
                '-vf', implode(',', outroFilters($name, $variant, $acoustic, $intervals)),
                '-c:v', 'ffv1', '-threads', '1', '-c:a', 'pcm_s16le',
                '-fflags', '+bitexact', '-flags:v', '+bitexact', '-flags:a', '+bitexact', $container,
            ], passthrough: true));
            $digest = hash_file('sha256', $container);
            foreach ($shared ? [0, 1] : [0] as $member) {
                $episode = $identity . ($shared ? '-' . ($member + 1) : '');
                $rows[] = [
                    'split' => $split, 'season' => $version . '-' . $split, 'episode' => $episode,
                    'edition' => $name === 'alternate-edition' ? 'selected-alternate' : 'selected-default', 'case' => $name,
                    'seasonNumber' => 1, 'episodeNumber' => $shared ? 9 + $member : $number,
                    'path' => $chapter ? 'chapter' : 'fingerprint',
                    'expectedStartMs' => $intervals === [] ? null : $intervals[$member][0] * 1000,
                    'expectedAbstention' => $credit === null || $name === 'shared-unowned',
                    'visualCreditIntervalsMs' => array_map(static fn(array $interval): array => [$interval[0] * 1000, $interval[1] * 1000], $intervals),
                    'source' => ['linkId' => $episode, 'episodeId' => $episode, 'fileId' => $identity, 'fileHash' => $digest,
                        'path' => basename($container), 'durationMs' => $duration * 1000, 'audioStreamIndex' => 1,
                        'sourceTimestampOrigin' => 0.0, 'chapters' => []],
                ];
            }
            unlink($wav);
            unlink($metadata);
        }
    }
    IndentedJson::write($output . '/manifest.json', [
        'version' => $version, 'kind' => 'synthetic',
        'labelProvenance' => 'Original generated picture and audio. First-credit labels are fixed insertion times, independent of detector output. No external media.',
        'episodes' => $rows,
    ]);
    echo $output, "/manifest.json\n";
}

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['output'], ['ffmpeg' => 'ffmpeg', 'variant' => '1']);
    if (!in_array($options['variant'], ['1', '2'], true)) {
        throw new InvalidArgumentException('--variant must be 1 or 2.');
    }
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . OUTRO_USAGE);
    exit(2);
}
$executor = null;
try {
    Requirements::check();
    $output = rtrim((string) $options['output'], '/');
    if (!is_dir($output) && !mkdir($output, 0777, true)) {
        throw new RuntimeException('Cannot create ' . $output . '.');
    }
    $executor = new EngineExecutor(new ExecutionContext(getenv()));
    outroGenerate($executor, $output, (string) $options['ffmpeg'], (int) $options['variant']);
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $executor?->close();
}
exit($status);

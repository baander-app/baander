#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\IndentedJson;
use Baander\DevQualification\Fixtures\Media\MersenneTwister;
use Baander\DevQualification\Fixtures\Media\SyntheticMelody;
use Baander\DevQualification\Fixtures\Media\WaveFile;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const INTRO_USAGE = 'Usage: php tests/Fixtures/Intro/generate.php [--delayed-titles] OUTPUT' . "\n"
    . 'Writes deterministic PCM inputs and labels; no downloaded or personal media.' . "\n"
    . '--delayed-titles generates the two-to-five-minute cold-open cohort.' . "\n";
const INTRO_VERSION = 'synthetic-intro-v2';
const INTRO_RATE = SyntheticMelody::RATE;

function introMusic(int $seed, int $seconds): string
{
    $random = new MersenneTwister($seed);
    $notes = [];
    for ($index = 0; $index < $seconds * 4 + 1; $index++) {
        $notes[] = $random->choice(SyntheticMelody::NOTES);
    }
    return SyntheticMelody::pcm($notes, $seconds);
}

function introMux(EngineExecutor $executor, string $wav, ?string $metadata, string $container): void
{
    $chapters = $metadata === null ? [] : ['-i', $metadata, '-map_metadata', '1', '-map_chapters', '1'];
    $executor->run(new ProcessSpec([
        'ffmpeg', '-nostdin', '-v', 'error', '-y', '-i', $wav, ...$chapters,
        '-c:a', 'pcm_s16le', '-fflags', '+bitexact', '-flags:a', '+bitexact', $container,
    ], passthrough: true));
}

function introAbsolute(string $path): string
{
    return realpath($path) ?: throw new RuntimeException('Cannot resolve ' . $path . '.');
}

function introWrite(string $path, string $contents): void
{
    if (file_put_contents($path, $contents) !== strlen($contents)) {
        throw new RuntimeException('Cannot write ' . $path . '.');
    }
}

/** Puts the same 30-second title after three different cold opens. */
function introGenerateDelayed(EngineExecutor $executor, string $output): void
{
    $rows = [];
    $theme = introMusic(104729, 30);
    foreach ([1 => 120, 2 => 170, 3 => 300] as $number => $start) {
        $identity = 'delayed-' . $number;
        $background = str_repeat(introMusic(234571 + ($number - 1) * 17, 32), 19);
        $track = substr($background, 0, $start * INTRO_RATE * 2) . $theme
            . substr($background, 0, (600 - $start - 30) * INTRO_RATE * 2);
        $wav = $output . '/' . $identity . '.wav';
        WaveFile::writeMono16($wav, INTRO_RATE, $track);
        $container = $output . '/' . $identity . '.mkv';
        introMux($executor, $wav, null, $container);
        $rows[] = [
            'split' => 'development', 'season' => 'delayed-titles', 'episode' => $identity,
            'seasonNumber' => 1, 'episodeNumber' => $number, 'edition' => 'selected-default',
            'path' => 'fingerprint', 'expected' => ['startMs' => $start * 1000, 'endMs' => ($start + 30) * 1000],
            'source' => ['linkId' => $identity, 'episodeId' => $identity, 'fileId' => $identity,
                'fileHash' => hash_file('sha256', $container), 'path' => basename($container),
                'durationMs' => 600000, 'audioStreamIndex' => 0, 'sourceTimestampOrigin' => 0, 'chapters' => []],
        ];
    }
    IndentedJson::write($output . '/manifest.json', ['version' => 'delayed-titles-v1', 'kind' => 'synthetic', 'episodes' => $rows]);
    echo $output, "/manifest.json\n";
}

function introGenerate(EngineExecutor $executor, string $output): void
{
    $rows = [];
    foreach (['development' => 104729, 'held-out' => 7919] as $split => $seed) {
        $theme = introMusic($seed, 30);
        $specs = [
            ['chapter', 8, 'chapter'],
            ['standard', 12, 'shared'],
            ['cold-open', 47, 'shared'],
            ['alternate-edition', 23, 'shared'],
            ['pilot', null, 'absent'],
            ['unique-intro-miss', 31, 'unique'],
            ['late-intro', 70, 'late'],
        ];
        $samples = '';
        foreach ($specs as $number => [$name, $start, $kind]) {
            $identity = $split . '-' . $name;
            $path = $output . '/' . $identity . '.wav';
            $samples = introMusic($seed + 100 + $number, 125);
            if ($start !== null) {
                $segment = $kind === 'unique' ? introMusic($seed + 500, 30) : $theme;
                $samples = SyntheticMelody::overwrite($samples, $segment, $start);
            }
            // The same music under closing credits must not change the intro label.
            if ($kind === 'shared') {
                $samples = SyntheticMelody::overwrite($samples, $theme, 90);
            }
            WaveFile::writeMono16($path, INTRO_RATE, $samples);
            $source = ['linkId' => $identity, 'episodeId' => $identity, 'fileId' => $identity,
                'fileHash' => hash_file('sha256', $path), 'path' => introAbsolute($path), 'durationMs' => 125000,
                'audioStreamIndex' => 0, 'sourceTimestampOrigin' => 0.0,
                'chapters' => $kind === 'chapter' ? [['start' => $start, 'end' => $start + 30, 'title' => 'Opening']] : []];
            $rows[] = ['split' => $split, 'season' => INTRO_VERSION . '-' . $split, 'episode' => $identity,
                'seasonNumber' => 1, 'episodeNumber' => $number + 1,
                'edition' => $name === 'alternate-edition' ? 'selected-alternate' : 'selected-default',
                'provenance' => 'Generated PCM; boundaries fixed before detector execution; not independently labeled television.',
                'expected' => $start === null ? null : ['startMs' => $start * 1000, 'endMs' => ($start + 30) * 1000],
                'path' => $kind === 'chapter' ? 'chapter' : 'fingerprint', 'source' => $source];
        }
        // Two labeled occurrences share a single selected file, built from the last episode reversed.
        $combined = substr(str_repeat(SyntheticMelody::reversed($samples), 2), 0, 170 * INTRO_RATE * 2);
        foreach ([15, 105] as $start) {
            $combined = SyntheticMelody::overwrite($combined, $theme, $start);
        }
        $path = $output . '/' . $split . '-multi-episode.wav';
        WaveFile::writeMono16($path, INTRO_RATE, $combined);
        $digest = hash_file('sha256', $path);
        $headings = [['title' => 'S01E08', 'start' => 0, 'end' => 85], ['title' => 'S01E09', 'start' => 85, 'end' => 170]];
        foreach ([15, 105] as $index => $start) {
            $identity = $split . '-multi-' . $index;
            $rows[] = ['split' => $split, 'season' => INTRO_VERSION . '-' . $split, 'episode' => $identity,
                'seasonNumber' => 1, 'episodeNumber' => $index + 8,
                'edition' => 'selected-shared-file', 'provenance' => 'Generated PCM with episode chapter headings embedded in Matroska.',
                'expected' => ['startMs' => $start * 1000, 'endMs' => ($start + 30) * 1000], 'path' => 'fingerprint',
                'source' => ['linkId' => $identity, 'episodeId' => $identity, 'fileId' => $split . '-multi-file', 'fileHash' => $digest,
                    'path' => introAbsolute($path), 'durationMs' => 170000, 'audioStreamIndex' => 0,
                    'sourceTimestampOrigin' => 0.0, 'chapters' => $headings]];
        }
    }
    $converted = [];
    foreach ($rows as &$row) {
        $original = $row['source']['path'];
        if (!isset($converted[$original])) {
            $stem = substr($original, 0, -strlen('.wav'));
            $metadata = ";FFMETADATA1\n";
            foreach ($row['source']['chapters'] as $chapter) {
                $metadata .= sprintf("[CHAPTER]\nTIMEBASE=1/1000\nSTART=%d\nEND=%d\ntitle=%s\n", $chapter['start'] * 1000, $chapter['end'] * 1000, $chapter['title']);
            }
            introWrite($stem . '.ffmetadata', $metadata);
            introMux($executor, $original, $stem . '.ffmetadata', $stem . '.mkv');
            $converted[$original] = [$stem . '.mkv', hash_file('sha256', $stem . '.mkv')];
        }
        [$container, $digest] = $converted[$original];
        $row['source']['path'] = basename($container);
        $row['source']['fileHash'] = $digest;
    }
    unset($row);
    IndentedJson::write($output . '/manifest.json', ['version' => INTRO_VERSION, 'kind' => 'synthetic', 'episodes' => $rows]);
    echo $output, "/manifest.json\n";
}

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['output'], ['delayed-titles' => false]);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . INTRO_USAGE);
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
    if ($options['delayed-titles'] === true) {
        introGenerateDelayed($executor, $output);
    } else {
        introGenerate($executor, $output);
    }
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $executor?->close();
}
exit($status);

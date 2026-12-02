#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\DevQualification\Fixtures\Media\IndentedJson;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

const OPENING_CREDIT_USAGE = 'Usage: php scripts/outro/opening-credit-challenge.php MANIFEST OUTPUT [--ffmpeg PATH]' . "\n"
    . 'Adds a development-only opening cast card without changing closing-credit labels.' . "\n";

/**
 * Components of the absolute, lexically normalized path; symbolic links stay unresolved.
 *
 * @return list<string>
 */
function openingCreditComponents(string $path): array
{
    $cwd = getcwd() ?: throw new RuntimeException('Cannot read the working directory.');
    $parts = [];
    foreach (explode('/', str_starts_with($path, '/') ? $path : $cwd . '/' . $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return $parts;
}

function openingCreditRelative(string $path, string $start): string
{
    $target = openingCreditComponents($path);
    $base = openingCreditComponents($start);
    $common = 0;
    while ($common < min(count($target), count($base)) && $target[$common] === $base[$common]) {
        $common++;
    }
    $relative = [...array_fill(0, count($base) - $common, '..'), ...array_slice($target, $common)];
    return $relative === [] ? '.' : implode('/', $relative);
}

function openingCreditChallenge(EngineExecutor $executor, string $manifestPath, string $output, string $ffmpeg): void
{
    $contents = file_get_contents($manifestPath);
    if ($contents === false) {
        throw new RuntimeException('Cannot read ' . $manifestPath . '.');
    }
    $manifest = json_decode($contents, false, flags: JSON_THROW_ON_ERROR);
    if (!$manifest instanceof stdClass || !is_array($manifest->episodes ?? null)) {
        throw new RuntimeException('The manifest has no episode list.');
    }
    $rows = array_values(array_filter($manifest->episodes, static fn(stdClass $row): bool => $row->split === 'development'));
    foreach ($rows as $row) {
        $source = $row->source->path;
        $row->source->path = str_starts_with($source, '/') ? $source : dirname($manifestPath) . '/' . $source;
    }
    $target = array_find($rows, static fn(stdClass $row): bool => $row->case === 'opening-theme')
        ?? throw new RuntimeException('The manifest has no development opening-theme case.');
    if (hash_file('sha256', $target->source->path) !== $target->source->fileHash) {
        throw new RuntimeException('The selected source changed after its labels were frozen');
    }
    $card = $output . '/opening-cast-card.mkv';
    $condition = 'gte(t,10)*lt(t,40)';
    $filters = ["drawbox=x=0:y=0:w=iw:h=ih:color=black:t=fill:enable='$condition'"];
    foreach ([['STARRING ORIGINAL ACTORS', 40], ['ACTOR ONE AS CHARACTER', 80], ['PRODUCED BY ORIGINAL FIXTURE', 120]] as [$text, $y]) {
        $filters[] = "drawtext=text='$text':fontcolor=white:fontsize=14:x=(w-tw)/2:y=$y:enable='$condition'";
    }
    $executor->run(new ProcessSpec([
        $ffmpeg, '-nostdin', '-v', 'error', '-y', '-i', $target->source->path, '-map', '0:v:0', '-map', '0:a:0',
        '-vf', implode(',', $filters), '-c:v', 'ffv1', '-threads', '1', '-c:a', 'copy',
        '-fflags', '+bitexact', '-flags:v', '+bitexact', $card,
    ], passthrough: true));
    $target->source->path = $card;
    $target->source->fileHash = hash_file('sha256', $card);
    $target->case = 'opening-cast-card';
    $target->expectedAbstention = true;
    foreach ($rows as $row) {
        $row->source->path = openingCreditRelative($row->source->path, $output);
    }
    $manifest->version = 'opening-cast-card-development-v1';
    $manifest->episodes = $rows;
    $manifest->labelProvenance = 'Original generated development media. A visual opening cast card was inserted at 10-40 seconds over the existing opening theme. All closing-credit labels remain unchanged. Multiple plausible sequences require abstention. No held-out media included.';
    IndentedJson::write($output . '/manifest.json', $manifest);
    echo $output, "/manifest.json\n";
}

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['manifest', 'output'], ['ffmpeg' => 'ffmpeg']);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . OPENING_CREDIT_USAGE);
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
    openingCreditChallenge($executor, (string) $options['manifest'], $output, (string) $options['ffmpeg']);
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $executor?->close();
}
exit($status);

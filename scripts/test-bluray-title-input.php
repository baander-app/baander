#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Fixtures\Media\CommandLine;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Runtime\Requirements;

require dirname(__DIR__) . '/vendor/autoload.php';

const TITLE_INPUT_USAGE = 'Usage: php scripts/test-bluray-title-input.php FFMPEG HDMV_FOLDER HDMV_ISO' . "\n"
    . "Verifies FFmpeg's explicit playlist selection on the synthetic HDMV release fixture." . "\n";

function titleInputDecode(EngineExecutor $executor, string $ffmpeg, string $source, string $position, ?int $playlist): ProcessResult
{
    $select = $playlist === null ? [] : ['-playlist', (string) $playlist];
    return $executor->run(new ProcessSpec([
        $ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error',
        '-threads', '2', '-ss', $position, '-protocol_whitelist', 'file,bluray',
        '-format_whitelist', 'mpegts', ...$select, '-i', 'bluray:' . $source,
        '-map', '0:v:0', '-an', '-frames:v', '1', '-filter_threads', '1',
        '-pix_fmt', 'rgb24', '-threads', '1', '-f', 'rawvideo', 'pipe:1',
    ], timeout: 60.0), new CompletionPolicy(null));
}

function titleInputFrame(EngineExecutor $executor, string $ffmpeg, string $source, string $position): string
{
    $result = titleInputDecode($executor, $ffmpeg, $source, $position, 1);
    if ($result->exitCode !== 0) {
        throw new RuntimeException(sprintf('%s at %ss: %s', $source, $position, $result->stderr));
    }
    if (strlen($result->stdout) !== 1920 * 1080 * 3) {
        throw new RuntimeException(sprintf('%s at %ss returned an unexpected frame size.', $source, $position));
    }
    return $result->stdout;
}

function titleInputCheck(EngineExecutor $executor, string $ffmpeg, string $folder, string $iso): void
{
    $marker = (110 * 1920 + 160) * 3;
    foreach (['0', '4.2', '8.2'] as $channel => $position) {
        $decoded = titleInputFrame($executor, $ffmpeg, $folder, $position);
        if ($decoded !== titleInputFrame($executor, $ffmpeg, $iso, $position)) {
            throw new RuntimeException(sprintf('Folder and ISO frames differ at %ss.', $position));
        }
        $pixel = array_values(unpack('C3', $decoded, $marker) ?: []);
        $others = array_filter($pixel, static fn(int $value, int $index): bool => $index !== $channel && $value > 60, ARRAY_FILTER_USE_BOTH);
        if ($pixel[$channel] < 180 || $others !== []) {
            throw new RuntimeException(sprintf('Unexpected chapter marker at %ss: [%s]', $position, implode(', ', $pixel)));
        }
        echo sprintf('Folder and ISO decoded the same playlist frame at %ss.', $position), "\n";
    }
    if (titleInputDecode($executor, $ffmpeg, $iso, '0', null)->exitCode === 0) {
        throw new RuntimeException('Implicit selection accepted a disc without a long playlist.');
    }
    if (titleInputDecode($executor, $ffmpeg, $iso, '0', 99999)->exitCode === 0) {
        throw new RuntimeException('Explicit selection accepted a missing playlist.');
    }
    echo "Implicit short-playlist and explicit missing-playlist checks passed.\n";
}

function titleInputExisting(string $path): string
{
    return realpath($path) ?: throw new RuntimeException('No such file or directory: ' . $path);
}

try {
    $options = CommandLine::parse(array_slice($_SERVER['argv'], 1), ['ffmpeg', 'hdmv_folder', 'hdmv_iso']);
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . TITLE_INPUT_USAGE);
    exit(2);
}
$executor = null;
try {
    Requirements::check();
    $executor = new EngineExecutor(new ExecutionContext(getenv()));
    titleInputCheck(
        $executor,
        titleInputExisting((string) $options['ffmpeg']),
        titleInputExisting((string) $options['hdmv_folder']),
        titleInputExisting((string) $options['hdmv_iso']),
    );
    $status = 0;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
} finally {
    $executor?->close();
}
exit($status);

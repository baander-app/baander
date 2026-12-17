#!/usr/bin/env php
<?php

// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Baander\DevCi\Images\DrillImageMirror;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\SignalScope;
use Baander\Process\Runtime\Requirements;

// CI appends `select`'s standard output to $GITHUB_ENV, where a PHP message would fail the step.
ini_set('display_errors', 'stderr');
require __DIR__ . '/bootstrap.php';

const USAGE = <<<'USAGE'
    Usage: ci-image-mirror.php <operation> <registry>/<owner>

    Copies of the Docker Hub images the CI drills pull, kept in <registry>/<owner>:
      copy    copy each image that has no copy yet, and confirm the copy keeps the source digest
      select  print a $GITHUB_ENV line for each copy that holds its source digest

    A missing, unreadable or different copy prints a GitHub warning and leaves that image on
    its source. Both operations exit 0 unless their arguments are wrong.

    USAGE;

$arguments = array_slice($_SERVER['argv'] ?? [], 1);
if (count($arguments) !== 2 || !in_array($arguments[0], ['copy', 'select'], true)) {
    fwrite(STDERR, USAGE);
    exit(2);
}
[$operation, $registry] = $arguments;

$warn = static function (string $message): void {
    fwrite(STDERR, '::warning::' . strtr($message, ['%' => '%25', "\r" => '%0D', "\n" => '%0A']) . "\n");
};
$transport = sys_get_temp_dir() . '/baander-image-mirror-' . bin2hex(random_bytes(6));
$signals = null;
$executor = null;
$status = 0;
try {
    Requirements::check();
    $signals = new SignalScope();
    $environment = getenv();
    $executor = new EngineExecutor(new ExecutionContext($environment));
    $mirror = DrillImageMirror::forRepository(dirname(__DIR__), $environment, $executor, $transport, $registry);
    foreach ($operation === 'copy' ? $mirror->copy($warn) : $mirror->select($warn) as $line) {
        echo $line, "\n";
    }
} catch (Throwable $failure) {
    $warn('The drill images stay on their sources. ' . $failure->getMessage());
} finally {
    $executor?->close();
    foreach (glob($transport . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($transport);
    if ($signals?->receivedSignal() !== null) {
        $status = 128 + $signals->receivedSignal();
    }
    $signals?->close();
}
exit($status);

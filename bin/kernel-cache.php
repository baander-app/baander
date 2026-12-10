#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Shared\Infrastructure\DependencyInjection\CompiledContainerMarker;
use Symfony\Component\Filesystem\Filesystem;

// The deployment's one-shot compile into the cache volume mounted at var/cache. A production
// kernel loads any existing compile without a freshness check, so the volume is emptied first,
// and the marker is written only after the compile succeeded.
require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__) . '/var/cache';
try {
    new Filesystem()->remove(new FilesystemIterator($root));
    $warmup = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/console', 'cache:warmup', '--no-interaction'], [STDIN, STDOUT, STDERR], $pipes);
    if ($warmup === false || proc_close($warmup) !== 0) {
        throw new RuntimeException('The container compile failed.');
    }
    new CompiledContainerMarker()->write($root);
} catch (Throwable $error) {
    fwrite(STDERR, 'Kernel cache compile failed: ' . $error->getMessage() . "\n");
    exit(1);
}

#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Baander\Configuration\ToolingConfiguration;
use Baander\DevQualification\Acceptance\BrowserCheckpoint;
use Baander\Containers\Docker\Client;
use Baander\Containers\Docker\Target;
use Baander\Containers\Docker\TargetResolver;
use Baander\Filesystem\AtomicFile;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Runtime\Requirements;

$executor = null;
try {
    Requirements::check();
    $repository = dirname(__DIR__);
    chdir($repository);
    $arguments = $argv ?? [];
    if (count($arguments) < 4 || count($arguments) > 6) {
        throw new RuntimeException('Usage: test-two-command-browser-checkpoint.php PHASE ARTIFACTS BASE_URL [NETWORK [UPSTREAM]]');
    }
    $environment = getenv();
    [$script, $phase, $artifacts, $baseUrl] = $arguments;
    $network = BrowserCheckpoint::network($arguments[4] ?? 'host');
    $upstream = BrowserCheckpoint::upstream($arguments[5] ?? '');
    if ($phase === 'cleanup') {
        exit(BrowserCheckpoint::cleanup($artifacts, $environment));
    }
    $configuration = ToolingConfiguration::forRepository(dirname(__DIR__), $environment);
    $budget = $phase === 'movie-recovery'
        ? min(735, $configuration->budgets->seconds('workerCapacity'))
        : $configuration->budgets->seconds('browser');
    $executor = new EngineExecutor(ExecutionContext::bounded($budget, $environment, $repository));
    if (is_file($artifacts . '/browser-container')) {
        $target = Target::fromArray(AtomicFile::readJson($artifacts . '/browser-container')['target']);
    } else {
        $target = new TargetResolver($executor, $environment)->resolve($configuration->docker, $artifacts . '/browser-transport');
    }
    $status = new BrowserCheckpoint(new Client($executor, $target, $environment), $configuration, $environment, $repository)->run($phase, $artifacts, $baseUrl, $network, $upstream);
    $executor->close();
    exit($status);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $executor?->close();
    exit($error instanceof CommandFailure ? $error->getCode() : 1);
}

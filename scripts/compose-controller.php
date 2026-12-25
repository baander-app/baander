#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\Deployment\Turnkey\ConfigurationFile;
use Baander\Deployment\Turnkey\Controller;
use Baander\Process\Runtime\Requirements;

require __DIR__ . '/bootstrap.php';
try {
    Requirements::check();
    $environment = getenv();
    $arguments = array_slice($_SERVER['argv'] ?? [], 1);
    $stateDirectory = $environment[ConfigurationFile::STATE_DIRECTORY] ?? '/state';
    $controller = new Controller(dirname(__DIR__), $stateDirectory, $environment);
    if ($arguments === ['--healthcheck']) {
        exit($controller->healthy() ? 0 : 1);
    }
    if ($arguments === ['stop', '--workers-removed']) {
        $controller->report($controller->stop(workersRemoved: true));
        exit(0);
    }
    if ($arguments !== []) {
        throw new InvalidArgumentException('Use compose-controller.php [--healthcheck | stop --workers-removed].');
    }
    exit($controller->serve());
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit($error->getCode() > 0 && $error->getCode() <= 255 ? $error->getCode() : 1);
}

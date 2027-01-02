<?php

declare(strict_types=1);

// Hands the saved prepared release over as a controller does, in a process of its own that a test
// can kill: the arguments are the state root and a file for this process's identifier.
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\Release\ReleaseHandover;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;

require dirname(__DIR__, 2) . '/resources/controller-autoload.php';

[, $root, $identifier] = $_SERVER['argv'];
$store = new InstanceStateStore($root);
$executor = new EngineExecutor(ExecutionContext::bounded(0.5, ProcessEnvironment::clean()));
$instance = $store->load('persistent');
$lock = $store->lock('persistent');
file_put_contents($identifier, (string) getmypid());
try {
    new ReleaseHandover($store, $executor)->run($instance, $lock, ReleaseHandover::RESUME, $instance['prepared_release']);
} catch (CommandFailure $error) {
    exit($error->getCode());
}

<?php

declare(strict_types=1);

use Baander\Containers\Docker\Target;
use Baander\DevEnvironment\Host\Gateway;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\DevEnvironment\WorkflowError;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

// Configures the gateway of the state root in the first argument through the Docker executable in the second, as a
// workflow process of its own that a signal can reach, and prints the outcome. A third argument names a file that
// receives this process's pid before the workflow starts.
[, $root, $executable] = $_SERVER['argv'];
$pidFile = $_SERVER['argv'][3] ?? null;
if ($pidFile !== null) {
    file_put_contents($pidFile, (string) getmypid());
}
$runner = new EngineExecutor(ExecutionContext::bounded(120, ProcessEnvironment::clean()));
$instance = [
    'id' => 'persistent',
    'hostname' => 'baander.test',
    'project' => 'owned',
    'docker' => new Target($executable, 'unix:///tmp/host-fixture-docker.sock', 'daemon', 'selected', null)->toArray(),
];
try {
    new Gateway(new InstanceStateStore($root), $runner)->configure($instance, ['images' => ['nginx_image' => ['resolvedId' => 'nginx@sha256:original']]]);
    $outcome = ['code' => 0, 'message' => null];
} catch (WorkflowError $error) {
    $outcome = ['code' => $error->getCode(), 'message' => $error->getMessage()];
} finally {
    $runner->close();
}
echo json_encode($outcome, JSON_THROW_ON_ERROR);

<?php

declare(strict_types=1);
use Baander\DevEnvironment\Tests\Support\GatewayDockerState;
use Swoole\Process;

$arguments = array_slice($_SERVER['argv'], 4);
if (is_file($_SERVER['argv'][1] . '/reload-fails') && in_array('reload', $arguments, true)) {
    fwrite(STDERR, 'Gateway reload fixture failed');
    exit(17);
}
require dirname(__DIR__, 4) . '/vendor/autoload.php';
GatewayDockerState::run($_SERVER['argv']);
// `interrupt-workflow` names the workflow's pid and `interrupt-commands` lists, one per line, the commands such as
// `network rm` or `compose up` during which the workflow receives SIGINT, as Ctrl-C would send it, after the
// command has taken effect.
$workflow = $_SERVER['argv'][1] . '/interrupt-workflow';
$commands = $_SERVER['argv'][1] . '/interrupt-commands';
$file = array_search('--file', $arguments, true);
$command = ($arguments[0] ?? null) === 'compose' && $file !== false
    ? 'compose ' . ($arguments[$file + 2] ?? '')
    : implode(' ', array_slice($arguments, 0, 2));
if (is_file($workflow) && is_file($commands) && in_array($command, file($commands, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], true)) {
    Process::kill((int) file_get_contents($workflow), 2);
    usleep(500_000);
}

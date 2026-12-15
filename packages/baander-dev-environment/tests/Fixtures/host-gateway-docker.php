<?php

declare(strict_types=1);
use Baander\DevEnvironment\Tests\Support\GatewayDockerState;

$arguments = array_slice($_SERVER['argv'], 4);
if (is_file($_SERVER['argv'][1] . '/reload-fails') && in_array('reload', $arguments, true)) {
    fwrite(STDERR, 'Gateway reload fixture failed');
    exit(17);
}
require dirname(__DIR__, 4) . '/vendor/autoload.php';
GatewayDockerState::run($_SERVER['argv']);

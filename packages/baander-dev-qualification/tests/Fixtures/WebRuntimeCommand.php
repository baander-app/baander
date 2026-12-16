#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\DevQualification\Tests\Support\WebDockerState;

$arguments = array_slice($_SERVER['argv'], 1);
$input = stream_get_contents(STDIN);
file_put_contents(
    getenv('WEB_RUNTIME_CALLS'),
    json_encode(
        ['binary' => basename($_SERVER['argv'][0]), 'arguments' => $arguments, 'input' => $input],
        JSON_THROW_ON_ERROR,
    ) . "\n",
    FILE_APPEND | LOCK_EX,
);
if (basename($_SERVER['argv'][0]) === 'tar') {
    $index = array_search('-cf', $arguments, true);
    file_put_contents($arguments[$index + 1], 'checkout-fixture');
    chmod($arguments[$index + 1], 0600);
    exit(0);
}
if ($arguments === ['context', 'show']) {
    echo "web-fixture\n";
    exit(0);
}
require dirname(__DIR__, 4) . '/vendor/autoload.php';
if ($arguments[0] !== 'context') {
    array_splice($arguments, 0, 2);
}
WebDockerState::handle($arguments, getenv('WEB_RUNTIME_CALLS'));
$mode = getenv('WEB_RUNTIME_MODE');
if ($arguments[0] === 'cp') {
    if ((fileperms($arguments[1]) & 0777) !== 0644 || (fileperms(dirname($arguments[1])) & 0777) !== 0700) {
        fwrite(STDERR, 'Checkout must be private on the host and readable after copying to the app.');
        exit(61);
    }
}
if ($arguments[0] === 'network' && $arguments[1] === 'create' && $mode === 'early-failure') {
    fwrite(STDERR, 'network-characterization-failure');
    exit(37);
}
if ($arguments[0] === 'rm' || $arguments[0] === 'network' && $arguments[1] === 'rm') {
    exit(in_array($mode, ['cleanup-failure', 'fixture-failure'], true) ? 53 : 0);
}
if (in_array('redis-cli', $arguments, true)) {
    echo "PONG\n";
}
if (in_array('http://127.0.0.1:9200/api/server', $arguments, true)) {
    echo '{"server":{"settings":{"task_worker_num":0}}}';
}
if (in_array('safari', $arguments, true)) {
    if ($mode === 'safari-mismatch') {
        echo "wrong-baseline\n";
    } else {
        echo file_get_contents(getenv('WEB_RUNTIME_ROOT') . '/tests/Fixtures/WebRuntime/safari-in-progress.txt');
    }
}
$reloaded = getenv('WEB_RUNTIME_CALLS') . '.reloaded';
if (in_array('PATCH', $arguments, true)) {
    touch($reloaded);
}
if (in_array('pgrep', $arguments, true)) {
    if (in_array('-o', $arguments, true)) {
        echo "10\n";
    } elseif (in_array('-f', $arguments, true)) {
        echo "20\n";
    } else {
        echo is_file($reloaded) ? "41\n42\n" : "31\n32\n";
    }
}
if (in_array('Health degradation detected', $arguments, true)) {
    $line = static fn(string $component): string => json_encode([
        'message' => 'Health degradation detected: {component} is unhealthy.',
        'context' => ['component' => $component],
        'datetime' => new DateTimeImmutable()->format('Y-m-d\\TH:i:s.uP'),
    ]) . "\n";
    echo match ($mode) {
        'postgres-late' => is_file(getenv('WEB_RUNTIME_CALLS') . '.diagnosed') ? $line('postgresql') : '',
        'postgres-twice' => $line('postgresql') . $line('postgresql'),
        default => $line('postgresql'),
    } . $line('redis');
}
if ($arguments[0] === 'inspect' && in_array('--format', $arguments, true)) {
    echo "172.19.0.3\n";
}
$command = implode(' ', $arguments);
if (str_contains($command, 'getent ahosts postgres')) {
    echo "getent ahosts postgres exited 2 after 4 ms: \n";
}
if (str_contains($command, '/proc/net/tcp')) {
    touch(getenv('WEB_RUNTIME_CALLS') . '.diagnosed');
    echo <<<'PROC'
        pid 31
        stat 31 (php) S 20 10 10 0 -1 4194560 9000 0 0 0 40 8 0 0 20 0 1 0 5000
        wchan do_sys_poll
        syscall 7 0x7ffc8a1b2c40 0x1 0x7530 0x0 0x0 0x0 0x7ffc8a1b2bf8 0x7f3a1b2c3d4e
        socket 9001
        socket 9002
        pid 32
        stat 32 (php) S 20 10 10 0 -1 4194560 9000 0 0 0 40 8 0 0 20 0 1 0 5001
        wchan do_epoll_wait
        syscall 232 0x5 0x7ffc8a1b0000 0x400 0x1f4 0x0 0x0 0x7ffc8a1affe8 0x7f3a1b2c3d4e
        socket 9003
        tcp
          sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
           0: 040013AC:A1B2 030013AC:1538 02 00000000:00000000 01:00000064 00000003  1000        0 9001 1 0000000000000000 100 0 0 10 -1
           1: 040013AC:A1B4 020013AC:18EB 01 00000000:00000000 00:00000000 00000000  1000        0 9003 1 0000000000000000 20 4 30 10 -1
        udp
           sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode ref pointer drops
          10: 0100007F:D431 0B00007F:0035 01 00000000:00000000 00:00000000 00000000  1000        0 9002 2 0000000000000000 0
        arp
        IP address       HW type     Flags       HW address            Mask     Device
        172.19.0.3       0x1         0x2         02:42:ac:13:00:03     *        eth0

        PROC;
}
if (in_array('psql', $arguments, true)) {
    echo "web-runtime-admin@baander.app\nweb-runtime-super-admin@baander.app\n";
}
if (in_array('tail', $arguments, true)) {
    echo 'owned-serve-diagnostic';
}
if (in_array('security-runtime-secret-canary', $arguments, true)) {
    if ($mode === 'canary') {
        echo "security-runtime-secret-canary\n";
        exit(0);
    }
    exit(1);
}
if (in_array('tests/Fixtures/security-runtime.php', $arguments, true) && $mode === 'fixture-failure') {
    fwrite(STDERR, 'security-characterization-failure');
    exit(29);
}

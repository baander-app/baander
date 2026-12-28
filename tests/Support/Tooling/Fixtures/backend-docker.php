#!/usr/bin/env php
<?php

declare(strict_types=1);

use Swoole\Process;

$directory = getenv('BACKEND_FAKE_ROOT');
$arguments = array_slice($_SERVER['argv'], 1);
file_put_contents(
    $directory . '/commands.jsonl',
    json_encode($arguments, JSON_THROW_ON_ERROR) . "\n",
    FILE_APPEND | LOCK_EX,
);
if (in_array($arguments[0] ?? '', ['--context', '--host'], true)) {
    $arguments = array_slice($arguments, 2);
}
while (in_array($arguments[0] ?? '', ['--tls', '--tlsverify', '--tlscacert', '--tlscert', '--tlskey'], true)) {
    $option = array_shift($arguments);
    if (!in_array($option, ['--tls', '--tlsverify'], true)) {
        array_shift($arguments);
    }
}
$statePath = $directory . '/state.json';
$state = is_file($statePath) ? json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR) : ['containers' => [], 'projects' => []];
$save = static function () use (&$state, $statePath): void {
    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
};
$failure = getenv('BACKEND_FAIL_STAGE') ?: '';
$copy = static function (string $source, string $target) use ($directory): void {
    $resolve = static function (string $path) use ($directory): string {
        if (preg_match('/^([^:]+):(.*)$/', $path, $match) === 1) {
            return $directory . '/containers/' . $match[1] . $match[2];
        }
        return $path;
    };
    $source = $resolve($source);
    $target = $resolve($target);
    if (!file_exists($source)) {
        fwrite(STDERR, 'Error response from daemon: Could not find the file ' . $source . "\n");
        exit(1);
    }
    $transfer = static function (string $from, string $to) use (&$transfer): void {
        if (is_dir($from)) {
            if (!is_dir($to)) {
                mkdir($to, 0700, true);
            }
            foreach (new DirectoryIterator($from) as $entry) {
                if (!$entry->isDot()) {
                    $transfer($entry->getPathname(), $to . '/' . $entry->getFilename());
                }
            }
        } else {
            if (!is_dir(dirname($to))) {
                mkdir(dirname($to), 0700, true);
            }
            copy($from, $to);
        }
    };
    $transfer($source, $target);
};
$command = $arguments[0] ?? '';
if ($command === 'context' && ($arguments[1] ?? '') === 'show') {
    echo 'fixture-current';
    exit(0);
}
if ($command === 'context' && ($arguments[1] ?? '') === 'inspect') {
    echo json_encode([['Endpoints' => ['docker' => ['Host' => 'unix:///baander.app/' . $arguments[2] . '.sock']]]]);
    exit(0);
}
if ($command === 'image' && ($arguments[1] ?? '') === 'inspect') {
    if (in_array('--format', $arguments, true)) {
        echo 'sha256:' . str_repeat(str_contains($arguments[array_key_last($arguments)], ':build-') ? 'b' : 'a', 64);
        exit(0);
    }
    $layout = ['version' => 1, 'root' => getenv('BACKEND_APP_HOME') ?: '/var/www/html'];
    echo json_encode([['Config' => ['Labels' => ['org.baander.application-layout' => json_encode($layout)], 'Env' => ['APP_HOME=' . $layout['root']], 'WorkingDir' => $layout['root']]]]);
    exit(0);
}
if ($command === 'info') {
    if (is_file($directory . '/cleanup-started')) {
        usleep((int) (getenv('BACKEND_CLEANUP_DELAY_MICROSECONDS') ?: 0));
    }
    file_put_contents(
        $directory . '/docker-environment.json',
        json_encode(
            [
                'tls' => getenv('DOCKER_TLS_VERIFY'),
                'certificates' => getenv('DOCKER_CERT_PATH'),
            ],
            JSON_THROW_ON_ERROR,
        ),
    );
    echo in_array('{{.NCPU}} {{.MemTotal}}', $arguments, true) ? (getenv('BACKEND_HOST_SIZE') ?: '16 68719476736') . "\n" : '{"ID":"fixture-daemon"}';
    exit(0);
}
if ($command === 'create') {
    $name = $arguments[array_search('--name', $arguments, true) + 1];
    $labels = [];
    foreach ($arguments as $index => $argument) {
        if ($argument === '--label') {
            [$key, $value] = explode('=', $arguments[$index + 1], 2);
            $labels[$key] = $value;
        }
    }
    $state['containers'][$name] = ['id' => hash('sha256', $name), 'labels' => $labels];
    $save();
    mkdir($directory . '/containers/' . $name . '/tmp/baander-run', 0700, true);
    echo hash('sha256', $name);
    exit(0);
}
if ($command === 'compose') {
    if (($arguments[1] ?? '') === 'version') {
        echo "Docker Compose fixture\n";
        exit(0);
    }
    $project = $arguments[array_search('--project-name', $arguments, true) + 1];
    if (in_array('config', $arguments, true)) {
        echo json_encode(['services' => ['app' => ['image' => 'app'], 'postgres' => ['image' => 'postgres'], 'redis' => ['image' => 'redis']], 'networks' => ['private' => ['name' => $state['configured_names']['network'] ?? $project . '_private']], 'volumes' => ['postgres_data' => ['name' => $state['configured_names']['volume'] ?? $project . '_postgres_data'], 'redis_data' => ['name' => $project . '_redis_data']]]);
        exit(0);
    }
    if (in_array('down', $arguments, true)) {
        unset($state['projects'][$project]);
        $save();
        exit(($failure === 'cleanup' || getenv('BACKEND_FAIL_CLEANUP') === '1') ? 7 : 0);
    }
    if (in_array('logs', $arguments, true)) {
        echo "compose log\n";
        exit(0);
    }
    if (in_array('ps', $arguments, true)) {
        $service = $arguments[array_key_last($arguments)];
        $name = substr(hash('sha256', $project . $service), 0, 12);
        if (!is_dir($directory . '/containers/' . $name . '/tmp/baander-run')) {
            mkdir($directory . '/containers/' . $name . '/tmp/baander-run', 0700, true);
        }
        echo $name;
        exit(0);
    }
    $file = $arguments[array_search('--file', $arguments, true) + 1];
    $config = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $state['projects'][$project] = $config['services']['app']['labels'];
    $save();
    exit(0);
}
if ($command === 'cp') {
    $copy($arguments[1], $arguments[2]);
    exit(0);
}
if ($command === 'exec') {
    $position = array_search('scripts/backend-test-runner.php', $arguments, true);
    if (array_any($arguments, static fn(string $argument): bool => str_contains($argument, 'doctrine:migrations:migrate'))) {
        echo "service setup retained\n";
    }
    if ($position === false) {
        if (str_contains($arguments[array_key_last($arguments)], '/proc/[0-9]*')) {
            echo "7\tS (sleeping)\tdo_epoll_wait\tphp phpunit-wrapper.php\n";
        }
        exit(0);
    }
    $app = $arguments[3];
    $mode = $arguments[$position + 1];
    if ($failure === 'cancel' && $mode === 'discover') {
        echo "before cancellation\n";
        $fields = file_get_contents('/proc/self/stat')
            |> (static fn(string $stat): string => substr($stat, strrpos($stat, ')') + 2))
            |> (static fn(string $stat): array => explode(' ', $stat));
        Process::kill((int) $fields[1], 15);
        usleep(2_000_000);
    }
    if ($failure === $mode) {
        if ($mode === 'run') {
            $started = $directory . '/containers/' . $app . '/tmp/baander-run/' . $arguments[$position + 3] . '.started';
            mkdir($started, 0700, true);
            file_put_contents($started . '/7.log', "21:00:00 FixtureTest::testHangs\n");
        }
        fwrite(STDERR, $mode . ' fixture failure');
        exit(5);
    }
    $run = $directory . '/containers/' . $app . '/tmp/baander-run';
    if ($mode === 'discover') {
        $files = ['tests/Unit/FixtureTest.php' => ['FixtureTest::testWorks']];
        if (in_array(getenv('BACKEND_SERVICES'), ['1', 'mixed'], true)) {
            $files = [
                ...(getenv('BACKEND_SERVICES') === 'mixed' ? $files : []),
                'tests/Functional/FirstTest.php' => ['FirstTest::testWorks'],
                'tests/Integration/SecondTest.php' => ['SecondTest::testWorks'],
            ];
        }
        if (getenv('BACKEND_NATIVE') === '1') {
            $files['tests/Unit/Shared/Infrastructure/Swoole/ZEngineBootstrapRuntimeTest.php'] = ['ZEngineBootstrapRuntimeTest::testWorks'];
        }
        $coverage = getenv('BACKEND_COVERAGE') === '1';
        if ($coverage) {
            mkdir($run . '/phpunit-cache/code-coverage', 0700, true);
            file_put_contents($run . '/phpunit-cache/code-coverage/warmed', 'static analysis');
        }
        $runId = array_find($arguments, static fn(string $argument): bool => str_starts_with($argument, '--run-id='));
        file_put_contents(
            $run . '/discovery.json',
            json_encode(['files' => $files, 'seed' => 1, 'coverage' => $coverage, 'runId' => $runId === null ? 'fixture' : substr($runId, strlen('--run-id=')), 'reports' => []], JSON_THROW_ON_ERROR),
        );
    } elseif ($mode === 'run') {
        $lane = $arguments[$position + 3];
        // The ordinary lane and the lanes that belong beside it each wait until the other has
        // started, so they finish only when the coordinator runs them at the same time.
        if (getenv('BACKEND_LANE_RENDEZVOUS') === '1') {
            touch($directory . '/started-' . $lane);
            $partner = match (true) {
                $lane !== 'ordinary' => 'ordinary',
                getenv('BACKEND_NATIVE') === '1' => 'native',
                default => 'stack-*',
            };
            $started = static fn(): bool => (glob($directory . '/started-' . $partner) ?: []) !== [];
            $deadline = microtime(true) + 60;
            while (!$started() && microtime(true) < $deadline) {
                usleep(100_000);
            }
            if (!$started()) {
                fwrite(STDERR, $lane . ' lane never ran beside ' . $partner);
                exit(9);
            }
        }
        file_put_contents(
            $run . '/' . $lane . '.result.json',
            json_encode(
                ['status' => 0, 'identities' => ['FixtureTest::testWorks'], 'cache' => is_file($run . '/phpunit-cache/code-coverage/warmed')],
                JSON_THROW_ON_ERROR,
            ),
        );
        echo "lane output retained\n";
    } elseif ($mode === 'merge') {
        // The union of the shards' run directories; the real merge also checks that they agree.
        foreach (array_slice($arguments, $position + 3) as $shard) {
            foreach (glob($directory . '/containers/' . $app . $shard . '/*') ?: [] as $path) {
                if (is_file($path)) {
                    copy($path, $run . '/' . basename($path));
                }
            }
        }
    }
    exit(0);
}
if ($command === 'rm') {
    $identifier = $arguments[array_key_last($arguments)];
    foreach ($state['containers'] as $name => $container) {
        if ($name === $identifier || $container['id'] === $identifier) {
            unset($state['containers'][$name]);
        }
    }
    $save();
    exit(($failure === 'cleanup' || getenv('BACKEND_FAIL_CLEANUP') === '1') ? 7 : 0);
}
if ($command === 'logs') {
    echo "container log\n";
    exit(0);
}
if ($command === 'container' && ($arguments[1] ?? '') === 'inspect') {
    $name = $arguments[array_key_last($arguments)];
    if (isset($state['containers'][$name])) {
        $container = $state['containers'][$name];
        echo json_encode([['Name' => '/' . $name, 'Id' => $container['id'], 'Config' => ['Labels' => $container['labels']]]]);
        exit(0);
    }
    foreach ($state['projects'] as $project => $labels) {
        if (in_array($name, [substr(hash('sha256', $project . 'app'), 0, 12), hash('sha256', $project . 'app')], true)) {
            echo json_encode([['Name' => '/' . $project . '-app-1', 'Id' => $state['project_ids'][$project] ?? hash('sha256', $project . 'app'), 'Config' => ['Labels' => $labels], 'Mounts' => [['Type' => 'volume', 'Name' => 'anonymous-fixture-volume']]]]);
            exit(0);
        }
    }
    fwrite(STDERR, 'Error: No such container: ' . $name);
    exit(1);
}
if ($command === 'container' && ($arguments[1] ?? '') === 'ls') {
    $filter = array_search('--filter', $arguments, true);
    if ($filter !== false) {
        $project = substr($arguments[$filter + 1], strlen('label=com.docker.compose.project='));
        if (isset($state['projects'][$project])) {
            echo substr(hash('sha256', $project . 'app'), 0, 12);
        }
    }
    exit(0);
}
if ($command === 'inspect') {
    echo '[{"Mounts":[{"Type":"volume","Name":"anonymous-fixture-volume"}]}]';
    exit(0);
}
if (in_array($command, ['network', 'volume'], true) && ($arguments[1] ?? '') === 'inspect') {
    $name = $arguments[array_key_last($arguments)];
    if (isset($state['foreign_resources'][$command][$name])) {
        echo json_encode([$state['foreign_resources'][$command][$name]]);
        exit(0);
    }
    fwrite(STDERR, 'Error: No such ' . $command . ': ' . $name);
    exit(1);
}
if (in_array($command, ['ps', 'network', 'volume'], true)) {
    if ($failure === 'inventory' && $command === 'volume') {
        fwrite(STDERR, "inventory fixture failure\n");
        exit(8);
    }
    $filter = array_search('--filter', $arguments, true);
    if ($filter !== false) {
        if (str_starts_with($arguments[$filter + 1], 'label=com.baander.backend.run=')) {
            echo implode("\n", array_keys($state['containers']));
            exit(0);
        }
        $project = substr($arguments[$filter + 1], strlen('label=com.docker.compose.project='));
        if (isset($state['projects'][$project]) && $command === 'ps') {
            echo substr(hash('sha256', $project . 'app'), 0, 12);
        }
    }
    exit(0);
}
exit(0);

#!/usr/bin/env php
<?php

declare(strict_types=1);

use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;

$arguments = array_slice($_SERVER['argv'], 3);
$state = getenv('RESOURCE_TEST_STATE');
file_put_contents($state . '/calls.jsonl', json_encode($arguments) . "\n", FILE_APPEND);
$command = $arguments[0] ?? '';
$images = is_file($state . '/images.json') ? json_decode(file_get_contents($state . '/images.json'), true, flags: JSON_THROW_ON_ERROR) : [];
$saveImages = static fn(array $images) => file_put_contents($state . '/images.json', json_encode($images, JSON_THROW_ON_ERROR));
$built = static function (string $name) use ($images): ?array {
    foreach ($images as $tag => $image) {
        if ($tag === $name || $image['Id'] === $name) {
            return ['Id' => $image['Id'], 'RepoTags' => [$tag], 'RepoDigests' => [], 'Config' => ['Labels' => $image['Labels'], 'Env' => ['APP_HOME=' . $image['root']], 'WorkingDir' => $image['root']]];
        }
    }
    return null;
};
if ($command === 'image' && ($arguments[1] ?? '') === 'inspect') {
    $root = is_file($state . '/wrong-layout') ? '/srv/baander' : '/var/www/html';
    $name = end($arguments);
    $image = $built($name);
    if ($image === null && (str_starts_with($name, 'baander-check:') || str_starts_with($name, 'sha256:'))) {
        fwrite(STDERR, 'Error response from daemon: No such image: ' . $name);
        exit(1);
    }
    $image ??= ['Config' => ['Labels' => ['org.baander.application-layout' => json_encode(['version' => 1, 'root' => $root])], 'Env' => ['APP_HOME=' . $root], 'WorkingDir' => $root]];
    echo ($arguments[2] ?? '') === '--format' ? json_encode($image['Config']['Labels']) : json_encode([$image]);
} elseif ($command === 'image' && ($arguments[1] ?? '') === 'ls') {
    $filter = array_search('--filter', $arguments, true);
    foreach ($images as $tag => $image) {
        if ($filter === false || in_array(substr($arguments[$filter + 1], strlen('label=')), array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($image['Labels']), $image['Labels']), true)) {
            [$repository, $version] = explode(':', $tag, 2);
            echo json_encode(['Repository' => $repository, 'Tag' => $version, 'ID' => $image['Id']]) . "\n";
        }
    }
} elseif ($command === 'image' && ($arguments[1] ?? '') === 'rm') {
    $saveImages(array_filter($images, static fn(array $image, string $tag): bool => !in_array($arguments[2], [$tag, $image['Id']], true), ARRAY_FILTER_USE_BOTH));
} elseif ($command === 'build') {
    $labels = [];
    $root = '';
    foreach ($arguments as $index => $argument) {
        if ($argument === '--label') {
            [$key, $value] = explode('=', $arguments[$index + 1], 2);
            $labels[$key] = $value;
        } elseif ($argument === '--build-arg' && str_starts_with($arguments[$index + 1], 'APP_HOME=')) {
            $root = substr($arguments[$index + 1], strlen('APP_HOME='));
        }
    }
    $tag = $arguments[array_search('--tag', $arguments, true) + 1];
    $images[$tag] = ['Id' => 'sha256:' . hash('sha256', json_encode([$tag, $labels], JSON_THROW_ON_ERROR)), 'Labels' => $labels, 'root' => $root];
    $saveImages($images);
} elseif ($command === 'info') {
    echo json_encode(['ID' => is_file($state . '/wrong-daemon') ? 'foreign-daemon' : 'owned-daemon']);
} elseif ($command === 'create') {
    if (!is_file($state . '/receipt.json') && glob($state . '/baander-check-*/resources.json') === []) {
        exit(80);
    }
    $name = $arguments[array_search('--name', $arguments, true) + 1];
    [$key, $value] = explode('=', $arguments[array_search('--label', $arguments, true) + 1], 2);
    file_put_contents($state . '/resource.json', json_encode(['Id' => str_repeat('a', 64), 'Name' => '/' . $name, 'Config' => ['Labels' => [$key => $value]]]));
    if (is_file($state . '/fail-create')) {
        exit(9);
    }
    echo str_repeat('a', 64) . "\n";
} elseif ($command === 'container' && ($arguments[1] ?? '') === 'inspect') {
    if (is_file($state . '/inspect-fails')) {
        fwrite(STDERR, 'authorization denied');
        exit(1);
    }
    $resource = is_file($state . '/resource.json') ? json_decode(file_get_contents($state . '/resource.json'), true, flags: JSON_THROW_ON_ERROR) : null;
    $identity = end($arguments);
    if ($resource === null || !in_array($identity, [$resource['Id'], ltrim($resource['Name'], '/')], true)) {
        fwrite(STDERR, 'Error: No such container: ' . end($arguments));
        exit(1);
    }
    echo '[' . file_get_contents($state . '/resource.json') . ']';
} elseif ($command === 'container' && ($arguments[1] ?? '') === 'ls') {
    if (is_file($state . '/resource.json')) {
        $resource = json_decode(file_get_contents($state . '/resource.json'), true, flags: JSON_THROW_ON_ERROR);
        echo json_encode(['Names' => ltrim($resource['Name'], '/'), 'ID' => $resource['Id']]);
    }
} elseif ($command === 'start') {
} elseif ($command === 'cp') {
    if (is_file($state . '/fail-copy')) {
        fwrite(STDERR, 'copy failed');
        exit(19);
    }
} elseif ($command === 'exec') {
    if (($arguments[1] ?? '') === '--user') {
        if (!is_file($state . '/execute')) {
            exit(is_file($state . '/check-success') ? 0 : 7);
        }
        // Run the check on the host under the umask that docker exec gives a command (runc sets 0000).
        require dirname(__DIR__, 5) . '/vendor/autoload.php';
        umask(0);
        $executor = new EngineExecutor(ExecutionContext::bounded(20, getenv()));
        try {
            $result = $executor->run(new ProcessSpec(array_slice($arguments, 4), cwd: $state . '/workdir'), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
        exit($result->exitCode);
    }
} elseif ($command === 'rm') {
    if (is_file($state . '/fail-remove')) {
        fwrite(STDERR, 'removal denied');
        exit(8);
    }
    unlink($state . '/resource.json');
} else {
    fwrite(STDERR, 'Unexpected ledger command');
    exit(79);
}

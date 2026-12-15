<?php

declare(strict_types=1);

// A stateful Docker stand-in for removal: the daemon's volumes and containers are JSON
// documents under the root, and every command is appended to docker-calls.jsonl. A
// fail-<step> file under the root makes that step fail.

$root = $_SERVER['argv'][1];
$arguments = array_slice($_SERVER['argv'], 4);
file_put_contents($root . '/docker-calls.jsonl', json_encode($arguments, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND);

$inventory = static function (string $kind) use ($root): array {
    $path = $root . '/' . $kind . '.json';
    if (!is_file($path)) {
        return [];
    }
    $json = (string) file_get_contents($path);
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
};
$keep = static function (string $kind, callable $predicate) use ($root, $inventory): void {
    $entries = $inventory($kind);
    $kept = array_filter($entries, $predicate) |> array_values(...);
    file_put_contents($root . '/' . $kind . '.json', json_encode($kept, JSON_THROW_ON_ERROR));
};

if (in_array('info', $arguments, true)) {
    echo '{"ID":"daemon"}';
} elseif (in_array('compose', $arguments, true) || in_array('stop', $arguments, true)) {
    if (in_array('stop', $arguments, true) && is_file($root . '/fail-stop')) {
        fwrite(STDERR, 'removal fixture: compose stop failed');
        exit(4);
    }
    if (in_array('down', $arguments, true)) {
        if (is_file($root . '/fail-down')) {
            fwrite(STDERR, 'removal fixture: compose down failed');
            exit(3);
        }
        if (in_array('--volumes', $arguments, true)) {
            // Compose removes only the volumes it created for the project, which carry its project label.
            $project = $arguments[array_search('--project-name', $arguments, true) + 1];
            $keep('volumes', static fn(array $volume): bool => ($volume['Labels']['com.docker.compose.project'] ?? null) !== $project);
        }
    }
} elseif ($arguments[0] === 'volume' && $arguments[1] === 'ls') {
    $names = array_column($inventory('volumes'), 'Name');
    echo in_array('--format', $arguments, true)
        ? implode("\n", array_map(static fn(string $name): string => json_encode(['Name' => $name], JSON_THROW_ON_ERROR), $names))
        : implode("\n", $names);
} elseif ($arguments[0] === 'volume' && $arguments[1] === 'inspect') {
    $found = array_column($inventory('volumes'), null, 'Name')[end($arguments)] ?? null;
    if ($found === null) {
        fwrite(STDERR, 'Error response from daemon: get ' . end($arguments) . ': no such volume');
        exit(1);
    }
    echo json_encode([$found], JSON_THROW_ON_ERROR);
} elseif ($arguments[0] === 'volume' && $arguments[1] === 'rm') {
    $name = end($arguments);
    if (is_file($root . '/fail-volume-rm')) {
        fwrite(STDERR, 'Error response from daemon: remove ' . $name . ': volume is in use - [container id]');
        exit(1);
    }
    $keep('volumes', static fn(array $volume): bool => $volume['Name'] !== $name);
} elseif ($arguments[0] === 'network' && $arguments[1] === 'inspect') {
    $name = end($arguments);
    $found = array_column($inventory('networks'), null, 'Name')[$name] ?? null;
    if ($found === null) {
        echo '[]';
        fwrite(STDERR, 'Error response from daemon: network ' . $name . ' not found');
        exit(1);
    }
    echo json_encode([$found], JSON_THROW_ON_ERROR);
} elseif ($arguments[0] === 'network' && $arguments[1] === 'rm') {
    $name = end($arguments);
    $keep('networks', static fn(array $network): bool => $network['Name'] !== $name);
} elseif ($arguments[0] === 'container' && $arguments[1] === 'inspect') {
    $identity = end($arguments);
    $found = array_find($inventory('containers'), static fn(array $container): bool => $container['Id'] === $identity || ltrim($container['Name'], '/') === $identity);
    if ($found === null) {
        fwrite(STDERR, 'Error: No such container: ' . $identity);
        exit(1);
    }
    echo json_encode([$found], JSON_THROW_ON_ERROR);
} elseif ($arguments[0] === 'container' && $arguments[1] === 'ls') {
    foreach ($inventory('containers') as $container) {
        echo json_encode(['ID' => $container['Id'], 'Names' => ltrim($container['Name'], '/')], JSON_THROW_ON_ERROR) . "\n";
    }
} elseif ($arguments[0] === 'rm') {
    $identity = end($arguments);
    if (is_file($root . '/fail-container-rm')) {
        fwrite(STDERR, 'Error response from daemon: container removal denied');
        exit(1);
    }
    $keep('containers', static fn(array $container): bool => $container['Id'] !== $identity);
} else {
    fwrite(STDERR, 'Unexpected removal fixture command: ' . implode(' ', $arguments));
    exit(79);
}

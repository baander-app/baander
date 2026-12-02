<?php

declare(strict_types=1);

/*
 * Checks native disc menu frames and keys through a disposable container. The
 * container has no network; a loopback relay on this host forwards the browser's
 * requests into it with docker exec, one forked child per connection.
 */

const RUN_USAGE = "Usage: php tests/Fixtures/DiscMenus/browser/run.php IMAGE hdmv|popup|dvd-chapter SOURCE OUTPUT\n";
const RUN_DOCKER_TIMEOUT = 15.0;
const RUN_BROWSER_TIMEOUT = 60.0;
const RUN_KEYS = ['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter'];

/**
 * @param non-empty-list<string> $command
 * @param array<string, string>|null $environment
 * @return array{int, string, string} Exit code, standard output and standard error.
 */
function runCommand(array $command, float $timeout, ?array $environment = null): array
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
    if ($process === false) {
        throw new RuntimeException('Cannot start ' . $command[0]);
    }
    $output = ['', ''];
    $open = [1 => $pipes[1], 2 => $pipes[2]];
    foreach ($open as $pipe) {
        stream_set_blocking($pipe, false);
    }
    $deadline = hrtime(true) / 1e9 + $timeout;
    while ($open !== []) {
        $remaining = $deadline - hrtime(true) / 1e9;
        if ($remaining <= 0) {
            proc_terminate($process, SIGKILL);
            proc_close($process);
            throw new RuntimeException(sprintf('%s timed out after %d seconds', implode(' ', array_slice($command, 0, 2)), $timeout));
        }
        $ready = array_values($open);
        $none = [];
        if (@stream_select($ready, $none, $none, (int) $remaining, (int) (fmod($remaining, 1) * 1e6)) === false) {
            continue;
        }
        foreach ($ready as $pipe) {
            $stream = array_search($pipe, $open, true);
            $chunk = fread($pipe, 65536);
            if ($chunk === false || ($chunk === '' && feof($pipe))) {
                fclose($pipe);
                unset($open[$stream]);
                continue;
            }
            $output[$stream - 1] .= $chunk;
        }
    }
    return [proc_close($process), $output[0], $output[1]];
}

/**
 * @param list<string> $arguments
 * @return array{int, string, string}
 */
function runDocker(array $arguments): array
{
    return runCommand(['docker', ...$arguments], RUN_DOCKER_TIMEOUT);
}

/** @param list<string> $arguments */
function runDockerChecked(array $arguments): string
{
    [$code, $stdout, $stderr] = runDocker($arguments);
    if ($code !== 0) {
        throw new RuntimeException('docker ' . $arguments[0] . ' failed: ' . trim($stderr));
    }
    return $stdout;
}

function runIdentity(string $field): string
{
    $status = file_get_contents('/proc/self/status') ?: throw new RuntimeException('Cannot read the process status');
    if (preg_match('/^' . $field . ':\s+(\d+)/m', $status, $match) !== 1) {
        throw new RuntimeException('Cannot read the process ' . $field);
    }
    return $match[1];
}

function runRedact(string $data, ?string $token = null): string
{
    if ($token !== null && $token !== '') {
        $data = str_replace($token, '[redacted]', $data);
    }
    return preg_replace('~(http://127\.0\.0\.1:[0-9]+/)[A-Za-z0-9_-]+/~', '$1[redacted]/', $data) ?? $data;
}

function runWaitForEndpoint(string $name): string
{
    for ($attempt = 0; $attempt < 70; $attempt++) {
        $logs = runDockerChecked(['logs', $name]);
        if (preg_match('~^http://127\.0\.0\.1:[0-9]+/[A-Za-z0-9_-]+/~m', $logs, $match) === 1) {
            return $match[0];
        }
        if (trim(runDockerChecked(['inspect', '--format', '{{.State.Running}}', $name])) !== 'true') {
            throw new RuntimeException('Disc probe container exited before opening its bridge');
        }
        usleep(100_000);
    }
    throw new RuntimeException('Disc probe container did not open its loopback bridge');
}

/** @param resource $connection */
function runReply($connection, int $status, string $type, string $body): void
{
    $reasons = [200 => 'OK', 400 => 'Bad Request', 404 => 'Not Found', 502 => 'Bad Gateway'];
    fwrite($connection, sprintf(
        "HTTP/1.0 %d %s\r\nContent-Type: %s\r\nContent-Length: %d\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n",
        $status,
        $reasons[$status],
        $type,
        strlen($body),
    ) . $body);
}

/**
 * Docker exec reaches only the isolated bridge's loopback endpoint.
 *
 * @param resource $connection
 * @param list<string> $arguments
 */
function runForward($connection, string $name, string $origin, string $type, string $target, array $arguments = []): void
{
    try {
        [$code, $body] = runDocker(['exec', $name, 'curl', '--max-time', '3', '-fsS', ...$arguments, $origin . $target]);
    } catch (RuntimeException) {
        runReply($connection, 502, 'text/plain; charset=utf-8', '');
        return;
    }
    if ($code !== 0) {
        runReply($connection, 502, 'text/plain; charset=utf-8', '');
        return;
    }
    runReply($connection, 200, $type, $body);
}

/** @param resource $connection */
function runRelay($connection, string $name, string $endpoint): void
{
    $origin = (string) preg_replace('~^(http://[^/]+).*$~', '$1', $endpoint);
    $root = substr($endpoint, strlen($origin));
    stream_set_timeout($connection, 5);
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && strlen($head) < 16384) {
        $line = fgets($connection);
        if ($line === false) {
            return;
        }
        $head .= $line;
    }
    $lines = explode("\r\n", $head);
    [$method, $target] = explode(' ', $lines[0]) + [1 => ''];
    $path = explode('?', $target, 2)[0];
    $length = '';
    foreach (array_slice($lines, 1) as $header) {
        if (stripos($header, 'content-length:') === 0) {
            $length = substr($header, strlen('content-length:')) |> trim(...);
        }
    }
    if ($method === 'GET') {
        $types = [$root => 'text/html; charset=utf-8', $root . 'frame' => 'image/jpeg', $root . 'state' => 'application/json'];
        if (!isset($types[$path])) {
            runReply($connection, 404, 'text/plain; charset=utf-8', '');
            return;
        }
        runForward($connection, $name, $origin, $types[$path], $target);
        return;
    }
    if ($method !== 'POST' || $target !== $root . 'key' || !ctype_digit($length) || (int) $length < 1 || (int) $length > 16) {
        runReply($connection, 400, 'text/plain; charset=utf-8', '');
        return;
    }
    $key = (string) stream_get_contents($connection, (int) $length);
    if (!in_array($key, RUN_KEYS, true)) {
        runReply($connection, 400, 'text/plain; charset=utf-8', '');
        return;
    }
    runForward($connection, $name, $origin, 'text/plain; charset=utf-8', $target, ['-X', 'POST', '--data', $key]);
}

/**
 * Serves the relay until the browser check exits.
 *
 * @param resource $server
 * @param array<string, string> $environment
 * @return array{int, string, string}
 */
function runBrowser($server, string $name, string $endpoint, array $environment): array
{
    $stdout = tmpfile() ?: throw new RuntimeException('Cannot create a browser log');
    $stderr = tmpfile() ?: throw new RuntimeException('Cannot create a browser log');
    $browser = proc_open(['node', __DIR__ . '/verify.cjs'], [0 => ['file', '/dev/null', 'r'], 1 => $stdout, 2 => $stderr], $pipes, null, $environment);
    if ($browser === false) {
        throw new RuntimeException('Cannot start node');
    }
    $children = [];
    $deadline = hrtime(true) / 1e9 + RUN_BROWSER_TIMEOUT;
    try {
        while (($status = proc_get_status($browser))['running']) {
            if (hrtime(true) / 1e9 > $deadline) {
                proc_terminate($browser, SIGKILL);
                throw new RuntimeException('The Chromium check timed out');
            }
            foreach ($children as $index => $child) {
                if (pcntl_waitpid($child, $childStatus, WNOHANG) !== 0) {
                    unset($children[$index]);
                }
            }
            $ready = [$server];
            $none = [];
            if (@stream_select($ready, $none, $none, 0, 100_000) !== 1) {
                continue;
            }
            $connection = @stream_socket_accept($server, 0);
            if ($connection === false) {
                continue;
            }
            $child = pcntl_fork();
            if ($child === 0) {
                pcntl_signal(SIGTERM, SIG_DFL);
                fclose($server);
                try {
                    runRelay($connection, $name, $endpoint);
                } catch (Throwable) {
                }
                fclose($connection);
                // exit skips the caller's finally blocks, which belong to the parent.
                exit(0);
            }
            fclose($connection);
            if ($child > 0) {
                $children[] = $child;
            }
        }
    } finally {
        foreach ($children as $child) {
            pcntl_waitpid($child, $childStatus);
        }
        proc_close($browser);
    }
    rewind($stdout);
    rewind($stderr);
    return [$status['exitcode'], (string) stream_get_contents($stdout), (string) stream_get_contents($stderr)];
}

function runCollectLogs(string $name, string $output, ?string $token): void
{
    foreach ([
        'container.log' => ['logs', $name],
        'vlc.log' => ['exec', $name, 'cat', '/tmp/probe-log/vlc.log'],
        'xvfb.log' => ['exec', $name, 'cat', '/tmp/probe-log/xvfb.log'],
    ] as $file => $arguments) {
        try {
            [, $stdout, $stderr] = runDocker($arguments);
            file_put_contents($output . '/' . $file, runRedact($stdout . $stderr, $token));
        } catch (RuntimeException $error) {
            file_put_contents($output . '/' . $file, $error->getMessage());
        }
    }
}

/**
 * @param list<string> $arguments
 * @return array{image: string, format: string, source: string, output: string}
 */
function runArguments(array $arguments): array
{
    if (count($arguments) !== 4 || !in_array($arguments[1], ['hdmv', 'popup', 'dvd-chapter'], true)) {
        throw new InvalidArgumentException('Expected IMAGE FORMAT SOURCE OUTPUT.');
    }
    $source = realpath($arguments[2]) ?: throw new InvalidArgumentException('No such source: ' . $arguments[2]);
    $output = str_starts_with($arguments[3], '/') ? $arguments[3] : (getcwd() ?: '.') . '/' . $arguments[3];
    return ['image' => $arguments[0], 'format' => $arguments[1], 'source' => $source, 'output' => $output];
}

try {
    $arguments = runArguments(array_slice($_SERVER['argv'], 1));
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . "\n" . RUN_USAGE);
    exit(2);
}
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static function (): never {
    throw new RuntimeException('Interrupted');
});
$status = 0;
$name = 'baander-disc-browser-' . bin2hex(random_bytes(6));
$privateToken = null;
try {
    if (file_exists($arguments['output']) || !mkdir($arguments['output'], 0777, true)) {
        throw new RuntimeException('The output directory must be new: ' . $arguments['output']);
    }
    $mount = is_file($arguments['source']) ? '/disc.iso' : '/disc';
    try {
        runDockerChecked([
            'run', '--pull=never', '-d', '--name', $name, '--network', 'none',
            '--read-only', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges',
            '--tmpfs', '/tmp:rw,nosuid,nodev,size=256m,mode=1777',
            '--user', runIdentity('Uid') . ':' . runIdentity('Gid'),
            '-v', $arguments['source'] . ':' . $mount . ':ro,z',
            '--entrypoint', 'php', $arguments['image'],
            '/disc-browser-probe.php', $arguments['format'] === 'dvd-chapter' ? 'dvd' : 'bluray',
            $mount, '--log', '/tmp/probe-log',
        ]);
        $endpoint = runWaitForEndpoint($name);
        $privateToken = trim((string) parse_url($endpoint, PHP_URL_PATH), '/');
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message) ?: throw new RuntimeException('Cannot listen: ' . $message);
        try {
            $port = (int) substr(strrchr((string) stream_socket_get_name($server, false), ':') ?: ':0', 1);
            $environment = array_replace(getenv(), [
                'DISC_PROBE_URL' => 'http://127.0.0.1:' . $port . '/' . $privateToken . '/',
                'DISC_PROBE_OUTPUT' => $arguments['output'],
                'DISC_PROBE_FORMAT' => $arguments['format'],
            ]);
            [$exitCode, $stdout, $stderr] = runBrowser($server, $name, $endpoint, $environment);
        } finally {
            fclose($server);
        }
        file_put_contents($arguments['output'] . '/browser.log', runRedact($stdout . $stderr, $privateToken));
        echo runRedact($stdout, $privateToken);
        if ($exitCode !== 0) {
            throw new RuntimeException('Chromium check failed. See ' . $arguments['output'] . '/browser.log.');
        }
    } finally {
        try {
            runCollectLogs($name, $arguments['output'], $privateToken);
        } finally {
            try {
                runDocker(['rm', '-f', $name]);
            } catch (RuntimeException) {
            }
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    $status = 1;
}
exit($status);

<?php

// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Baander\RegistryTests;

final class HttpContract
{
    /** The line the registry writes when it refuses its configuration at start. */
    private const string STARTUP_REFUSAL = 'Registry startup configuration or TLS initialization failed.';

    private string $directory;
    private string $enrollmentKey;
    private string $databasePassword;
    /**
     * One rqlite account for each encoding the password floor accepts: label => [username, password].
     *
     * @var array<string,array{string,string}>
     */
    private array $floorAccounts;
    /**
     * @var list<string>
     */
    private array $secrets = [];
    /**
     * @var array<string,mixed>
     */
    private array $config;
    /**
     * @var array<string,mixed>
     */
    private array $tls;
    /**
     * @var array<string,mixed>
     */
    private array $clientTls;
    private int $port;
    private int $databasePort;
    private string $server;
    private TlsTool $tool;
    private string $statePath;
    /**
     * @var list<Process>
     */
    private array $processes = [];
    /**
     * @var array<string,Process>
     */
    private array $children = [];

    public static function main(): void
    {
        $options = getopt('', ['server:', 'rqlited:', 'openssl:']);
        Runtime::requireThat(isset($options['server'], $options['rqlited']), 'Required: --server and --rqlited');
        $suite = new self();
        $suite->tool = TlsTool::required($options['openssl'] ?? null);
        $suite->directory = Runtime::temporaryDirectory('baander-registry-http-');
        try {
            $suite->execute($options['server'], $options['rqlited']);
        } catch (\Throwable $error) {
            foreach (['api', 'rqlite'] as $name) {
                $source = $suite->directory . '/' . $name . '.log';
                if (is_file($source)) {
                    $diagnostic = str_replace($suite->secrets, '[REDACTED]', file_get_contents($source));
                    file_put_contents('/tmp/registry-http-' . $name . '-failure.log', $diagnostic);
                    $lines = explode("\n", rtrim($diagnostic));
                    fwrite(STDERR, $name . ".log ends with:\n" . implode("\n", array_slice($lines, -20)) . "\n");
                }
            }
            throw $error;
        } finally {
            foreach ($suite->children as $child) {
                $child->close(false);
            }
            foreach (array_reverse($suite->processes) as $process) {
                $process->close(false);
            }
            Runtime::removeTree($suite->directory);
        }
    }

    private static function check(bool $condition, string $message): void
    {
        Runtime::requireThat($condition, $message);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function noSecrets(mixed $value): void
    {
        $serialized = is_string($value) ? $value : self::json($value);
        foreach ($this->secrets as $secret) {
            self::check(!str_contains($serialized, $secret), 'Registry exposed a credential, capability, key or digest.');
        }
    }

    /**
     * @return array<string,string>
     */
    private function headers(string $method, string $target, ?string $body, bool|string $enrollment): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($method === 'POST' && $target === '/api/servers/register') {
            $registration = json_decode($body ?? '', true);
            if (is_array($registration) && isset($registration['apiKey']) && is_string($registration['apiKey'])) {
                if (strlen($registration['apiKey']) === 64) {
                    $this->secrets[] = $registration['apiKey'];
                    $this->secrets[] = hash('sha256', $registration['apiKey']);
                }
                if ($enrollment) {
                    try {
                        $headers['X-Baander-Enrollment'] = Enrollment::issueToken($this->enrollmentKey, $registration, (int) (microtime(true) * 1000) + 60000);
                    } catch (\Throwable) {
                    }
                }
            }
        }
        if (is_string($enrollment)) {
            $headers['X-Baander-Enrollment'] = $enrollment;
        }
        if (isset($headers['X-Baander-Enrollment'])) {
            $this->secrets[] = $headers['X-Baander-Enrollment'];
        }
        return $headers;
    }

    /**
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function request(string $method, string $target, ?string $body = null, ?int $port = null, bool|string $enrollment = true, ?string $source = null): array
    {
        $tls = $this->tls;
        if ($source !== null) {
            $tls['bindto'] = $source . ':0';
        }
        $result = Http::request(
            'api.registry.baander.app',
            '127.0.0.1',
            $port ?? $this->port,
            $tls,
            $method,
            $target,
            $body,
            $this->headers($method, $target, $body, $enrollment),
        );
        return $this->decode($result);
    }

    /**
     * @param array{int,string,array<string,string>} $result
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function decode(array $result): array
    {
        [$status, $body, $headers] = $result;
        $this->noSecrets($body);
        $this->noSecrets($headers);
        return [
            $status,
            json_decode($body, true, 64, JSON_THROW_ON_ERROR),
            array_change_key_case($headers, CASE_LOWER),
        ];
    }

    private function socket(int $port): mixed
    {
        $context = stream_context_create([
            // A second write leaves at once instead of after the acknowledgement of the first.
            'socket' => ['tcp_nodelay' => true],
            'ssl' => $this->tls + ['peer_name' => 'api.registry.baander.app', 'verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $socket = @stream_socket_client('tls://127.0.0.1:' . $port, $code, $error, 3, STREAM_CLIENT_CONNECT, $context);
        self::check(is_resource($socket), 'Disposable TLS connection failed: ' . $error);
        stream_set_timeout($socket, 3);
        return $socket;
    }

    /**
     * @return array{int,array<string,mixed>}
     */
    private function raw(string $wire): array
    {
        return $this->send($wire, $this->port) |> $this->answer(...);
    }

    /** Returns the connection with its request sent and the answer still to read. */
    private function send(string $wire, int $port): mixed
    {
        $socket = $this->socket($port);
        while ($wire !== '') {
            $written = fwrite($socket, $wire);
            self::check($written !== false && $written > 0, 'Raw TLS request write failed.');
            $wire = substr($wire, $written);
        }
        return $socket;
    }

    /**
     * @return array{int,array<string,mixed>}
     */
    private function answer(mixed $socket): array
    {
        try {
            $response = '';
            while (!feof($socket)) {
                $chunk = fread($socket, 65536);
                self::check(
                    $chunk !== false && !stream_get_meta_data($socket)['timed_out'],
                    'Registry kept a raw request connection open.',
                );
                $response .= $chunk;
                self::check(strlen($response) <= 1048576, 'Raw response exceeded bound.');
            }
            [$head, $body] = explode("\r\n\r\n", $response, 2);
            preg_match('/^HTTP\/1\.[01] ([0-9]{3})/', $head, $match);
            self::check(isset($match[1]), 'Missing raw HTTP status.');
            $this->noSecrets($head);
            $this->noSecrets($body);
            return [(int) $match[1], json_decode($body, true, 64, JSON_THROW_ON_ERROR)];
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param array<string,mixed> $values
     */
    private function change(array $values): void
    {
        HttpProxy::state(
            $this->statePath,
            static function (array &$state) use ($values): void {
                $state = array_replace($state, $values);
            },
        );
    }

    /**
     * @param callable(array<string,mixed>):bool $predicate
     * @return array<string,mixed>
     */
    private function waitState(callable $predicate, float $timeout = 2): array
    {
        $until = microtime(true) + $timeout;
        do {
            $state = HttpProxy::state($this->statePath);
            if ($predicate($state)) {
                return $state;
            }
            usleep(10000);
        } while (microtime(true) < $until);
        throw new \RuntimeException('Disposable proxy fault did not reach the expected state.');
    }

    private function async(string $body, ?int $port = null): string
    {
        $path = $this->directory . '/request-' . (random_bytes(6) |> bin2hex(...)) . '.json';
        $headers = $this->headers('POST', '/api/servers/register', $body, true);
        $input = $path . '.input';
        file_put_contents(
            $input,
            self::json([
                'path' => $path,
                'body' => $body,
                'port' => $port ?? $this->port,
                'tls' => $this->tls,
                'headers' => $headers,
            ]),
        );
        $this->children[$path] = new Process([PHP_BINARY, dirname(__DIR__) . '/run_http_contract.php', '--request-file', $input]);
        return $path;
    }

    /**
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function await(string $path, float $timeout = 3): array
    {
        $until = microtime(true) + $timeout;
        while (!is_file($path) && microtime(true) < $until) {
            usleep(10000);
        }
        self::check(is_file($path), 'Concurrent request did not finish.');
        $result = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        self::check($this->children[$path]->wait(1) === 0, 'Concurrent request child failed.');
        $this->children[$path]->close();
        unset($this->children[$path]);
        if (isset($result['error'])) {
            throw new \RuntimeException($result['error']);
        }
        return $this->decode($result['result']);
    }

    /**
     * Polls a lookup and never calls /ready, so a pass shows the server restored readiness
     * by itself.
     */
    private function lookupRecovers(string $failure, float $timeout = 5): void
    {
        $until = microtime(true) + $timeout;
        do {
            if ($this->request('GET', '/api/servers/server-one')[0] === 200) {
                return;
            }
            usleep(100000);
        } while (microtime(true) < $until);
        throw new \RuntimeException($failure);
    }

    private function ready(int $port, float $timeout = 10, string $failure = 'Native TLS registry never became ready.'): void
    {
        $until = microtime(true) + $timeout;
        do {
            try {
                if ($this->request('GET', '/ready', port: $port)[0] === 200) {
                    return;
                }
            } catch (\Throwable) {
            }
            usleep(50000);
        } while (microtime(true) < $until);
        throw new \RuntimeException($failure);
    }

    /**
     * @param array<string,mixed> $config
     */
    private function launch(array $config, string $name, string $log = 'api.log'): Process
    {
        $path = $this->directory . '/' . $name . '.json';
        file_put_contents($path, self::json($config));
        return $this->processes[] = new Process([$this->server, '--config', $path], $this->directory . '/' . $log);
    }

    /**
     * @return list<string>
     */
    private function logLines(string $log = 'api.log'): array
    {
        return file($this->directory . '/' . $log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    private function logCount(string $prefix): int
    {
        return $this->logLines()
            |> (static fn(array $lines): array => array_filter($lines, static fn(string $line): bool => str_starts_with($line, $prefix)))
            |> count(...);
    }

    /**
     * @return array{int,Process}
     */
    private function graceful(int $grace, string $name, ?int $deadline = 1000, ?int $databaseDeadline = 500, string $log = 'api.log', int $sessions = 64): array
    {
        $config = $this->config;
        $config['api']['maximumSessions'] = $sessions;
        $port = Runtime::port();
        $config['api']['port'] = $port;
        $config['api']['shutdownGraceMs'] = $grace;
        if ($deadline === null) {
            unset($config['api']['deadlineMs']);
        } else {
            $config['api']['deadlineMs'] = $deadline;
        }
        if ($databaseDeadline === null) {
            unset($config['database']['deadlineMs']);
        } else {
            $config['database']['deadlineMs'] = $databaseDeadline;
        }
        $process = $this->launch($config, $name, $log);
        $this->ready($port);
        return [$port, $process];
    }

    /**
     * @param list<mixed> $statements
     * @return array<string,mixed>
     */
    private function database(array $statements, bool $read = false): array
    {
        [$status, $body] = Http::request(
            'rqlite.baander.app',
            '127.0.0.1',
            $this->databasePort,
            $this->clientTls,
            'POST',
            $read ? '/db/query?level=linearizable&associative' : '/db/execute?transaction',
            self::json($statements),
            [
                'Content-Type' => 'application/json',
                'Authorization' => 'Basic ' . base64_encode('registry:' . $this->databasePassword),
            ],
        );
        $result = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        self::check($status === 200 && isset($result['results']), 'Database request failed.');
        foreach ($result['results'] as $item) {
            self::check(!isset($item['error']), 'Database statement failed.');
        }
        return $result;
    }

    private function execute(string $server, string $rqlited): void
    {
        $this->server = $server;
        $d = $this->directory;
        Tls::authority($d, 'client-ca');
        Tls::authority($d, 'node-ca');
        [$dbKey, $dbCertificate] = Tls::certificate($d, 'database', 'rqlite.baander.app', authority: 'node-ca');
        [$apiKey, $apiCertificate] = Tls::certificate($d, 'api', 'api.registry.baander.app', authority: 'client-ca');
        [$clientKey, $clientCertificate] = Tls::certificate($d, 'client', authority: 'client-ca');
        // The file `openssl rand -hex 32` writes: 64 hexadecimal digits and a newline. The
        // registry drops the newline, so rqlite holds the digits alone.
        $this->databasePassword = bin2hex(random_bytes(32));
        file_put_contents($d . '/password', $this->databasePassword . "\n");
        // The last two bytes encode to "+/8=", so the base64 password never reads as hexadecimal.
        $this->floorAccounts = [
            '64 hexadecimal digits' => ['registry-hexadecimal', bin2hex(random_bytes(32))],
            'base64 of 32 bytes' => ['registry-base64', base64_encode(random_bytes(30) . "\xfb\xff")],
        ];
        $accounts = [['registry', $this->databasePassword], ...array_values($this->floorAccounts)];
        $auth = array_map(
            static fn(array $account): array => ['username' => $account[0], 'password' => $account[1], 'perms' => ['all']],
            $accounts,
        );
        file_put_contents($d . '/auth.json', self::json($auth));
        // The file `openssl rand -hex 32` writes: 64 hexadecimal digits and a newline. Every
        // byte of the file is key material, so capabilities are minted over the newline too.
        $this->enrollmentKey = bin2hex(random_bytes(32)) . "\n";
        file_put_contents($d . '/enrollment.key', $this->enrollmentKey);
        $this->secrets = [rtrim($this->enrollmentKey)];
        foreach ($accounts as [$username, $password]) {
            array_push($this->secrets, $password, base64_encode($username . ':' . $password));
        }
        $this->databasePort = Runtime::port();
        $this->port = Runtime::port();
        $raftPort = Runtime::port();
        $proxyPort = Runtime::port();
        $this->tls = ['cafile' => $d . '/client-ca.crt'];
        $this->clientTls = ['cafile' => $d . '/node-ca.crt', 'local_cert' => $clientCertificate, 'local_pk' => $clientKey];
        $this->statePath = $d . '/proxy-state.json';
        file_put_contents(
            $this->statePath,
            self::json([
                'delay' => 0,
                'holdWrites' => false,
                'hangSchema' => false,
                'readinessDelay' => 0,
                'malformedReadiness' => false,
                'closeReadiness' => false,
                'arrivals' => 0,
                'armed' => false,
                'writes' => 0,
                'completed' => false,
                'error' => null,
            ]),
        );
        $proxyConfig = [
            'port' => $proxyPort,
            'databasePort' => $this->databasePort,
            'certificate' => $dbCertificate,
            'key' => $dbKey,
            'clientCa' => $d . '/client-ca.crt',
            'ca' => $d . '/node-ca.crt',
            'clientCertificate' => $clientCertificate,
            'clientKey' => $clientKey,
            'state' => $this->statePath,
            'log' => $d . '/proxy.log',
        ];
        file_put_contents($d . '/proxy.json', self::json($proxyConfig));
        $proxy = $this->processes[] = new Process(
            [PHP_BINARY, dirname(__DIR__) . '/run_http_contract.php', '--proxy-file', $d . '/proxy.json'],
            $d . '/proxy-process.log',
        );
        $this->config = [
            'database' => [
                'endpoints' => [['url' => 'https://rqlite.baander.app:' . $proxyPort, 'connectAddress' => '127.0.0.1']],
                'ca' => $d . '/node-ca.crt',
                'certificate' => $clientCertificate,
                'key' => $clientKey,
                'username' => 'registry',
                'passwordFile' => $d . '/password',
                'connections' => 2,
                'deadlineMs' => 500,
            ],
            'api' => [
                'enrollmentKeyFile' => $d . '/enrollment.key',
                'address' => '127.0.0.1',
                'port' => $this->port,
                'certificate' => $apiCertificate,
                'key' => $apiKey,
                'deadlineMs' => 1000,
            ],
        ];
        $db = $this->processes[] = new Process(
            [
                $rqlited,
                '-node-id',
                'registry-http-test',
                '-http-addr',
                '127.0.0.1:' . $this->databasePort,
                '-raft-addr',
                '127.0.0.1:' . $raftPort,
                '-http-cert',
                $dbCertificate,
                '-http-key',
                $dbKey,
                '-http-ca-cert',
                $d . '/client-ca.crt',
                '-http-verify-client',
                '-auth',
                $d . '/auth.json',
                $d . '/data',
            ],
            $d . '/rqlite.log',
        );
        $api = $this->launch($this->config, 'config');
        $this->ready($this->port, 15);
        $registration = [
            'publicId' => 'server-one',
            'url' => 'https://music.baander.app',
            'name' => 'Baander native API',
            'version' => '1.0.0',
            'apiKey' => str_repeat('ab', 32),
        ];
        $encoded = self::json($registration);
        $owned = $registration;
        $timestamp = (int) (microtime(true) * 1000);
        $invalid = [
            false,
            'v1.bad',
            Enrollment::issueToken($this->enrollmentKey, $registration, $timestamp - 1),
            Enrollment::issueToken($this->enrollmentKey, $registration, $timestamp + 600000),
            Enrollment::issueToken($this->enrollmentKey, array_replace($registration, ['publicId' => 'wrong-id']), $timestamp + 60000),
            Enrollment::issueToken(
                $this->enrollmentKey,
                array_replace($registration, ['apiKey' => str_repeat('cd', 32)]),
                $timestamp + 60000,
            ),
        ];
        foreach ($invalid as $enrollment) {
            self::check(
                $this->request('POST', '/api/servers/register', $encoded, enrollment: $enrollment)[0] === 403,
                'Invalid enrollment accepted.',
            );
            self::check($this->request('GET', '/api/servers/server-one')[0] === 404, 'Invalid enrollment wrote metadata.');
        }
        $token = Enrollment::issueToken($this->enrollmentKey, $registration, $timestamp + 60000);
        $this->secrets[] = $token;
        $hostile = "POST /api/servers/register HTTP/1.1\r\nHost: api.registry.baander.app\r\nContent-Type: application/json\r\n";
        self::check(
            $this->raw($hostile . "X-Baander-Enrollment: {$token}\r\nX-Baander-Enrollment: {$token}\r\nContent-Length: " . strlen($encoded) . "\r\n\r\n" . $encoded)[0] === 403,
            'Duplicate enrollment accepted.',
        );
        self::check($this->request('GET', '/api/servers/server-one')[0] === 404, 'Duplicate enrollment wrote metadata.');
        [$status, $body] = $this->request('POST', '/api/servers/register', $encoded, enrollment: $token);
        self::check($status === 200 && $body['data']['revision'] === 1, 'Initial registration failed.');
        [$status, $body] = $this->request('POST', '/api/servers/register', $encoded, enrollment: false);
        self::check($status === 200 && $body['data']['revision'] === 2, 'Owner heartbeat failed.');
        [$status, $body] = $this->request('GET', '/api/servers/server-one');
        self::check($status === 200 && $body['data']['url'] === $registration['url'], 'Lookup failed.');
        $before = $body['data'];
        $update = array_replace(
            $owned,
            ['url' => 'https://updated.baander.app', 'name' => 'Updated owner metadata', 'version' => '2.0.0'],
        );
        [$status, $receipt] = $this->request('POST', '/api/servers/register', self::json($update), enrollment: false);
        self::check(
            $status === 200 && $receipt['data']['revision'] === $before['revision'] + 1,
            'Owner update revision failed.',
        );
        [$status, $updated] = $this->request('GET', '/api/servers/server-one');
        self::check(
            $status === 200 && $updated['data']['revision'] === $receipt['data']['revision'],
            'Owner update lookup failed.',
        );
        foreach (['url', 'name', 'version'] as $field) {
            self::check($updated['data'][$field] === $update[$field], 'Owner metadata update failed: ' . $field);
        }
        [$status, $replayed] = $this->request('POST', '/api/servers/register', $encoded, enrollment: $token);
        self::check(
            $status === 200 && $replayed['data']['revision'] === $updated['data']['revision'] + 1,
            'Owner replay revision failed.',
        );
        [$status, $body] = $this->request('GET', '/api/servers/server-one');
        self::check(
            $status === 200 && $body['data']['revision'] === $replayed['data']['revision'],
            'Owner replay lookup failed.',
        );
        foreach (['url', 'name', 'version'] as $field) {
            self::check($body['data'][$field] === $owned[$field], 'Owner replay must retain last-write-wins metadata.');
        }
        $registration = array_replace(
            $registration,
            [
                'apiKey' => str_repeat('cd', 32),
                'url' => 'https://attacker.baander.app',
                'name' => 'Hostile replacement',
                'version' => '99.0.0',
            ],
        );
        $snapshot = $body['data'];
        self::check(
            $this->request('POST', '/api/servers/register', self::json($registration))[0] === 403,
            'Hostile credential replaced owner.',
        );
        self::check(
            $this->request('GET', '/api/servers/server-one')[1]['data'] === $snapshot,
            'Hostile update changed metadata.',
        );
        $this->enrollmentKeyFloor($owned);
        $this->databasePasswordFloor($snapshot);
        foreach ([
            ['GET', '/api/servers/missing', null, 404],
            ['POST', '/api/servers/register', '{', 400],
            ['POST', '/api/servers/register', '{}', 422],
            ['POST', '/api/servers/register', str_repeat('[', 9) . '0' . str_repeat(']', 9), 400],
            ['POST', '/api/servers/register', str_repeat(' ', 8193), 413],
        ] as [$method, $target, $payload, $expected]) {
            self::check(
                $this->request($method, $target, $payload)[0] === $expected,
                'Public route validation failed: ' . $expected,
            );
        }
        $this->malformed($encoded, $owned, $snapshot, $hostile);
        $this->readBounds($hostile);
        $this->cipherPolicy();
        $this->groupPolicy();
        $this->concurrencyAndLimits($registration, $owned);
        $this->databaseAndLifecycle($registration, $owned, $encoded, $api, $db);
        $this->noSecrets(file_get_contents($d . '/api.log'));
        $this->noSecrets(file_get_contents($d . '/rqlite.log'));
        echo "PASS: native TLS API enrollment, owner replay, concurrent ownership, malformed JSON/wire types, "
            . "unchanged snapshots, secret exclusion, bounds, rate limits, waiting requests, uncertain commits, transient readiness "
            . "failures that keep lookups open, schema recovery without a readiness request, "
            . "outage, deadlines, shutdown during a schema write or readiness probe, and graceful/forced shutdown.\n";
    }

    /**
     * @param array<string,mixed> $owned
     * @param array<string,mixed> $snapshot
     */
    private function malformed(string $encoded, array $owned, array $snapshot, string $hostile): void
    {
        $cases = [
            ['invalid UTF-8', "{\"name\":\"\xff\"}", 400],
            ['trailing NUL', $encoded . "\x00", 400],
            ['embedded NUL', str_replace('Baander', "Baan\x00der", $encoded), 400],
            ['trailing JSON value', $encoded . ' {}', 400],
            ['scalar', 'true', 422],
            ['array', '[]', 422],
        ];
        foreach (['publicId' => 1, 'url' => [], 'name' => null, 'version' => false, 'apiKey' => (object) []] as $field => $value) {
            $cases[] = ['wrong ' . $field . ' type', self::json(array_replace($owned, [$field => $value])), 422];
        }
        foreach ($cases as [$label, $payload, $expected]) {
            self::check(
                $this->raw($hostile . 'Content-Length: ' . strlen($payload) . "\r\n\r\n" . $payload)[0] === $expected,
                $label,
            );
            self::check(
                $this->request('GET', '/api/servers/server-one')[1]['data'] === $snapshot,
                $label . ' changed metadata.',
            );
            self::check($this->request('GET', '/health')[0] === 200, $label . ' broke liveness.');
        }
        foreach (['/db/query', '/status'] as $target) {
            self::check($this->request('GET', $target)[0] === 404, 'Database route exposed: ' . $target);
        }
        foreach (['/db/execute', '/db/request', '/db/load', '/db/backup', '/join'] as $target) {
            self::check($this->request('POST', $target, '[]')[0] === 404, 'Database route exposed: ' . $target);
        }
        foreach ([
            $hostile . "Content-Length: 0\r\nContent-Length: 9\r\n\r\n",
            $hostile . "Content-Length: 0\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n",
            "GET /health HTTP/1.1\r\nHost: " . str_repeat('a', 8192) . "\r\n\r\n",
        ] as $wire) {
            [$status, $error] = $this->raw($wire);
            self::check(
                $status === 400 && $error === ['error' => 'Invalid or oversized HTTP request.'],
                'Malformed HTTP accepted.',
            );
        }
        $chunk = str_repeat(' ', 8193);
        [$status, $error] = $this->raw($hostile . "Transfer-Encoding: chunked\r\n\r\n" . (strlen($chunk) |> dechex(...)) . "\r\n" . $chunk . "\r\n0\r\n\r\n");
        self::check(
            $status === 413 && $error === ['error' => 'Invalid or oversized HTTP request.'],
            'Oversized chunk accepted.',
        );
        $claim = array_replace($owned, ['publicId' => 'pipelined-claim']);
        $body = self::json($claim);
        $token = Enrollment::issueToken($this->enrollmentKey, $claim, (int) (microtime(true) * 1000) + 60000);
        $this->secrets[] = $token;
        [$status, $body] = $this->raw(
            "GET /health HTTP/1.1\r\nHost: api.registry.baander.app\r\n\r\n"
                . $hostile
                . "X-Baander-Enrollment: {$token}\r\nContent-Length: "
                . strlen($body)
                . "\r\n\r\n"
                . $body,
        );
        self::check($status === 200 && $body === ['data' => ['alive' => true]], 'Pipelined health response failed.');
        self::check($this->request('GET', '/api/servers/pipelined-claim')[0] === 404, 'Pipelined claim executed.');
        self::check(
            $this->request('GET', '/api/servers/server-one')[1]['data'] === $snapshot,
            'Pipeline changed owner metadata.',
        );
        self::check($this->request('GET', '/health')[0] === 200, 'Pipeline broke liveness.');
    }

    /**
     * The key file must hold 256 bits by its encoding: 64 or more hexadecimal digits, or base64
     * or base64url of 32 or more bytes. Each instance takes the running API's configuration
     * with its own port and key file, so a refused start is the key file's doing.
     *
     * @param array<string,mixed> $owned
     */
    private function enrollmentKeyFloor(array $owned): void
    {
        $started = 0;
        $start = function (string $key) use (&$started): array {
            $name = 'enrollment-' . ++$started;
            $port = Runtime::port();
            file_put_contents($this->directory . '/' . $name . '.key', $key);
            $config = $this->config;
            $config['api'] = array_replace(
                $config['api'],
                ['port' => $port, 'enrollmentKeyFile' => $this->directory . '/' . $name . '.key'],
            );
            return [$port, $this->launch($config, $name, $name . '.log'), $name];
        };
        // The last two bytes encode to "+/" in base64 and to "-_" in base64url.
        $base64 = base64_encode(random_bytes(30) . "\xfb\xff");
        foreach ([
            '64 hexadecimal digits' => bin2hex(random_bytes(32)),
            'base64 of 32 bytes' => $base64,
            'unpadded base64url of 32 bytes' => rtrim(strtr($base64, '+/', '-_'), '='),
        ] as $label => $key) {
            $this->secrets[] = $key;
            [$port, $process, $name] = $start($key);
            $this->ready($port, failure: 'Registry did not start with an enrollment key of ' . $label . '.');
            $claim = array_replace($owned, ['publicId' => $name]);
            [$status, $body] = $this->request(
                'POST',
                '/api/servers/register',
                self::json($claim),
                $port,
                Enrollment::issueToken($key, $claim, (int) (microtime(true) * 1000) + 60000),
            );
            self::check(
                $status === 200 && $body['data']['revision'] === 1,
                'A capability minted under an enrollment key of ' . $label . ' did not authorize a first claim.',
            );
            $process->signal(SIGTERM);
            self::check($process->wait(3) === 0, 'Enrollment key instance did not stop.');
        }
        foreach ([
            '32 hexadecimal digits' => bin2hex(random_bytes(16)),
            '44 hexadecimal digits, which base64 would decode to 33 bytes' => bin2hex(random_bytes(22)),
            'base64 of 31 bytes' => base64_encode(random_bytes(31)),
            '64 characters that are neither hexadecimal nor base64' => substr(str_repeat('not base64! ', 6), 0, 64),
            ...self::refusedBase64Shapes(),
            '4097 hexadecimal digits' => str_repeat('a', 4097),
        ] as $label => $key) {
            [, $process, $name] = $start($key);
            $this->refusedAtStart($process, $name . '.log', 'Registry started with an enrollment key of ' . $label . '.');
        }
        echo "PASS: enrollment keys of 64 hexadecimal digits and of 32 bytes in base64 or base64url start the API and authorize a first claim; "
            . "shorter keys, other alphabets, malformed base64 and files over 4096 bytes are refused at start\n";
    }

    /**
     * Base64 texts the 256-bit rule refuses by their shape, although their digits alone would
     * count 32 bytes or more. Each holds a character that no hexadecimal value has.
     *
     * @return array<string,string>
     */
    private static function refusedBase64Shapes(): array
    {
        // The last group of base64url of these 32 bytes is "-_8"; a "/" there mixes in the other alphabet.
        $base64 = base64_encode(random_bytes(30) . "\xfb\xff");
        $base64url = rtrim(strtr($base64, '+/', '-_'), '=');
        // 44 digits of 33 bytes, the first one outside the hexadecimal digits.
        $thirtyThreeBytes = base64_encode(random_bytes(33));
        $digits = 'z' . substr($thirtyThreeBytes, 1);

        return [
            'base64 of 32 bytes that mixes the two alphabets' => substr($base64url, 0, -2) . '/8',
            '45 base64 digits, the last one alone in its group of four' => $digits . 'A',
            '44 base64 digits with padding that completes no group of four' => $digits . '=',
        ];
    }

    /** Requires an instance to exit 2 before it serves, logging the registry's startup refusal. */
    private function refusedAtStart(Process $process, string $log, string $failure): void
    {
        $exit = null;
        try {
            $exit = $process->wait(3);
        } catch (\RuntimeException) {
            // Still running: the registry accepted the file.
        }
        self::check($exit === 2 && in_array(self::STARTUP_REFUSAL, $this->logLines($log), true), $failure);
    }

    /**
     * The password the database client sends must hold 256 bits by its encoding, by the rule
     * the enrollment key follows, and its file at most 256 bytes. Each instance takes the
     * running API's configuration with its own port, account and password file, so a refused
     * start is the password file's doing.
     *
     * @param array<string,mixed> $snapshot the stored row of server-one, as a lookup returns it
     */
    private function databasePasswordFloor(array $snapshot): void
    {
        $started = 0;
        $start = function (string $username, string $file) use (&$started): array {
            $name = 'database-password-' . ++$started;
            $port = Runtime::port();
            file_put_contents($this->directory . '/' . $name . '.password', $file);
            $config = $this->config;
            $config['api']['port'] = $port;
            $config['database'] = array_replace(
                $config['database'],
                ['username' => $username, 'passwordFile' => $this->directory . '/' . $name . '.password'],
            );
            return [$port, $this->launch($config, $name, $name . '.log'), $name];
        };
        foreach ($this->floorAccounts as $label => [$username, $password]) {
            [$port, $process] = $start($username, $password . "\n");
            $this->ready($port, failure: 'Registry did not start with a database password of ' . $label . '.');
            [$status, $body] = $this->request('GET', '/api/servers/server-one', port: $port);
            self::check(
                $status === 200 && $body['data'] === $snapshot,
                'A lookup under a database password of ' . $label . ' did not return the stored row.',
            );
            $process->signal(SIGTERM);
            self::check($process->wait(3) === 0, 'Database password instance did not stop.');
        }
        foreach ([
            '32 hexadecimal digits' => bin2hex(random_bytes(16)) . "\n",
            '44 hexadecimal digits, which base64 would decode to 33 bytes' => bin2hex(random_bytes(22)) . "\n",
            'base64 of 31 bytes' => base64_encode(random_bytes(31)) . "\n",
            '64 characters that are neither hexadecimal nor base64' => substr(str_repeat('not base64! ', 6), 0, 64) . "\n",
            ...array_map(static fn(string $password): string => $password . "\n", self::refusedBase64Shapes()),
            '257 hexadecimal digits' => str_repeat('a', 257),
        ] as $label => $file) {
            [, $process, $name] = $start('registry', $file);
            $this->refusedAtStart($process, $name . '.log', 'Registry started with a database password of ' . $label . '.');
        }
        echo "PASS: database passwords of 64 hexadecimal digits and of 32 bytes in base64 start the API and serve a lookup; "
            . "shorter passwords, other alphabets, malformed base64 and files over 256 bytes are refused at start\n";
    }

    /**
     * Sends a request line by line that never ends, then stays idle. An unbounded read buffer
     * keeps reading until the session deadline; a bounded one refuses the request at once.
     */
    private function closedEarly(int $port, string $wire, string $label): void
    {
        $socket = $this->socket($port);
        try {
            stream_set_timeout($socket, 2);
            $start = microtime(true);
            while ($wire !== '') {
                $written = @fwrite($socket, $wire);
                if ($written === false || $written === 0) {
                    break;
                }
                $wire = substr($wire, $written);
            }
            $response = '';
            while (!feof($socket)) {
                $chunk = @fread($socket, 65536);
                self::check(!stream_get_meta_data($socket)['timed_out'], $label . ' kept the connection open.');
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $response .= $chunk;
            }
            self::check(microtime(true) - $start < 2, $label . ' kept the connection open.');
            // Unread request bytes make the kernel reset the connection, which can discard the 400.
            self::check(
                $response === '' || str_starts_with($response, 'HTTP/1.1 400 '),
                $label . ' was not refused with 400.',
            );
        } finally {
            fclose($socket);
        }
    }

    /**
     * The listener negotiates TLS 1.2 only with ECDHE key exchange: a client that offers only
     * static-RSA suites is refused after the same client with an ECDHE suite connects.
     */
    private function cipherPolicy(): void
    {
        $connect = fn(string $ciphers) => Http::connect(
            'api.registry.baander.app',
            '127.0.0.1',
            $this->port,
            $this->tls + ['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, 'ciphers' => $ciphers],
        );
        $control = $connect('ECDHE-RSA-AES128-GCM-SHA256');
        try {
            $crypto = stream_get_meta_data($control)['crypto'];
            self::check(
                $crypto['protocol'] === 'TLSv1.2' && $crypto['cipher_name'] === 'ECDHE-RSA-AES128-GCM-SHA256',
                'TLS 1.2 ECDHE control did not connect.',
            );
        } finally {
            fclose($control);
        }
        $refused = false;
        try {
            $connect('AES128-GCM-SHA256:AES256-GCM-SHA384') |> fclose(...);
        } catch (\RuntimeException) {
            $refused = true;
        }
        self::check($refused, 'Listener accepted static-RSA key exchange.');
        self::check($this->request('GET', '/health')[0] === 200, 'Refused handshake broke liveness.');
    }

    /**
     * The listener chooses the hybrid group whenever a client offers it, also when the client
     * lists a classical group first. A client that offers one classical group still connects
     * with it, under TLS 1.3 and, for the elliptic curves, under TLS 1.2.
     */
    private function groupPolicy(): void
    {
        $negotiate = fn(string $groups, string $protocol = '-tls1_3'): ?string => $this->tool->negotiate(
            $this->port,
            'api.registry.baander.app',
            $this->directory . '/client-ca.crt',
            $groups,
            [$protocol],
        );
        $curves = [
            'X25519' => 'X25519, 253 bits',
            'secp256r1' => 'ECDH, prime256v1, 256 bits',
            'X448' => 'X448, 448 bits',
            'secp384r1' => 'ECDH, secp384r1, 384 bits',
            'secp521r1' => 'ECDH, secp521r1, 521 bits',
        ];
        foreach ([...$curves, 'ffdhe2048' => 'DH, 2048 bits', 'ffdhe3072' => 'DH, 3072 bits'] as $group => $key) {
            self::check($negotiate($group) === $key, 'Listener refused a TLS 1.3 client that offers only ' . $group . '.');
        }
        foreach ($curves as $group => $key) {
            self::check($negotiate($group, '-tls1_2') === $key, 'Listener refused a TLS 1.2 client that offers only ' . $group . '.');
        }
        self::check(
            $negotiate(TlsTool::HYBRID) === TlsTool::HYBRID,
            'Listener did not negotiate the hybrid group with a client that offers it.',
        );
        self::check(
            $negotiate('X25519:' . TlsTool::HYBRID) === TlsTool::HYBRID,
            'Listener did not choose the hybrid group for a client that lists X25519 first.',
        );
        self::check($this->request('GET', '/health')[0] === 200, 'Key-exchange probes broke liveness.');
        echo "PASS: listener chooses the hybrid group when a client offers it, also behind X25519, "
            . "and connects with each classical group alone under TLS 1.3 and each curve under TLS 1.2\n";
    }

    private function readBounds(string $hostile): void
    {
        [$port, $process] = $this->graceful(1000, 'read-bounds', 10000);
        $chunked = $hostile . "Transfer-Encoding: chunked\r\n\r\n";
        $this->closedEarly($port, $chunked . '1;' . str_repeat('a', 65536), 'An unterminated chunk extension');
        $this->closedEarly($port, $chunked . "0\r\nX-Trailer: " . str_repeat('a', 65536), 'An unterminated trailer');
        self::check($this->request('GET', '/health', port: $port)[0] === 200, 'Unterminated chunk lines broke liveness.');
        $prefix = 'https://largest.baander.app/';
        $largest = [
            'publicId' => str_repeat('L', 128),
            'url' => $prefix . str_repeat('p', 2048 - strlen($prefix)),
            'name' => str_repeat("\u{1F600}", 128),
            'version' => str_repeat('9', 64),
            'apiKey' => str_repeat('9f', 32),
        ];
        // The default encoder escapes every name code point as a surrogate pair, the longest form.
        $payload = json_encode($largest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $token = Enrollment::issueToken($this->enrollmentKey, $largest, (int) (microtime(true) * 1000) + 60000);
        array_push($this->secrets, $largest['apiKey'], hash('sha256', $largest['apiKey']), $token);
        [$status, $body] = $this->raw(
            $hostile . "X-Baander-Enrollment: {$token}\r\nTransfer-Encoding: chunked\r\n\r\n"
                . (strlen($payload) |> dechex(...)) . "\r\n" . $payload . "\r\n0\r\n\r\n",
        );
        self::check($status === 200 && $body['data']['revision'] === 1, 'Largest chunked registration refused.');
        [$status, $body] = $this->request('GET', '/api/servers/' . $largest['publicId']);
        self::check(
            $status === 200 && $body['data']['name'] === $largest['name'] && $body['data']['url'] === $largest['url'],
            'Largest registration lookup failed.',
        );
        $process->signal(SIGTERM);
        self::check($process->wait(3) === 0, 'Read-bounds instance did not stop.');
    }

    /**
     * @param array<string,mixed> $owned
     * @param array<string,mixed> $registration
     */
    private function concurrencyAndLimits(array $registration, array $owned): void
    {
        $a = array_replace(
            $registration,
            ['publicId' => 'concurrent-owner', 'name' => 'Owner A', 'apiKey' => str_repeat('ef', 32)],
        );
        $b = array_replace(
            $registration,
            ['publicId' => 'concurrent-owner', 'name' => 'Owner B', 'apiKey' => str_repeat('12', 32)],
        );
        $pendingA = $this->async(self::json($a));
        $pendingB = $this->async(self::json($b));
        $claims = [$this->await($pendingA), $this->await($pendingB)];
        $statuses = [$claims[0][0], $claims[1][0]];
        sort($statuses);
        self::check($statuses === [200, 403], 'Concurrent claim did not select exactly one owner.');
        $winner = $claims[0][0] === 200 ? $a : $b;
        self::check(
            $this->request('GET', '/api/servers/concurrent-owner')[1]['data']['name'] === $winner['name'],
            'Concurrent owner metadata mismatch.',
        );
        self::check(
            $this->request('POST', '/api/servers/register', self::json($winner))[1]['data']['revision'] === 2,
            'Winning owner cannot heartbeat.',
        );
        $pending = $this->socket($this->port);
        fwrite($pending, "GET /health HTTP/1.1\r\nHost: api.registry.baander.app\r\n");
        $start = microtime(true);
        self::check(fread($pending, 1) === '' && feof($pending), 'Partial request retained a session.');
        self::check(microtime(true) - $start < 2.5, 'Partial request deadline exceeded.');
        fclose($pending);
        self::check($this->request('GET', '/health')[0] === 200, 'Partial request broke liveness.');
        $config = $this->config;
        $port = Runtime::port();
        $config['api'] = array_replace($config['api'], ['port' => $port, 'requestsPerSecond' => 1, 'burst' => 1]);
        $limited = $this->launch($config, 'limited');
        $this->ready($port);
        $statuses = [];
        for ($number = 2; $number < 7; ++$number) {
            [$status, , $headers] = $this->request('GET', '/api/servers/server-one', port: $port, source: '127.0.0.' . $number);
            $statuses[] = $status;
            if ($status === 429) {
                self::check(($headers['retry-after'] ?? null) === '1', 'Rate limit missing Retry-After.');
            }
        }
        $denied = $statuses
            |> (static fn(array $values): array => array_filter($values, static fn(int $status): bool => $status === 429))
            |> count(...);
        self::check(
            $denied >= 4,
            'Rate bucket was not global across source addresses.',
        );
        $limited->signal(SIGTERM);
        self::check($limited->wait(3) === 0, 'Rate-limited process did not stop cleanly.');
    }

    /**
     * @param array<string,mixed> $owned
     * @param array<string,mixed> $registration
     */
    private function databaseAndLifecycle(array $registration, array $owned, string $encoded, Process $api, Process $db): void
    {
        $uncertain = array_replace(
            $owned,
            [
                'publicId' => 'lost-response-committed',
                'apiKey' => str_repeat('ef', 32),
                'url' => 'https://uncertain.baander.app',
                'name' => 'Committed without acknowledgement',
            ],
        );
        $digest = hash('sha256', $uncertain['apiKey']);
        $query = [
            'SELECT public_id, credential_digest, url, name, version, created_ms, updated_ms, last_seen_ms, revision FROM registries WHERE public_id=?',
            $uncertain['publicId'],
        ];
        $this->change(['armed' => true]);
        try {
            [$status, $body, $headers] = $this->request('POST', '/api/servers/register', self::json($uncertain));
            $state = $this->waitState(static fn(array $state): bool => $state['completed']);
            self::check($state['error'] === null, 'Lost-response commit oracle failed: ' . ($state['error'] ?? ''));
            self::check($status === 503 && ($headers['retry-after'] ?? null) === '1', 'Uncertain write was acknowledged.');
            $public = self::json([$body, $headers]);
            foreach ([$uncertain['apiKey'], $digest, 'credential_digest', 'apiKey'] as $secret) {
                self::check(!str_contains($public, $secret), 'Uncertain write exposed credential metadata.');
            }
            $row = $this->database([$query], true)['results'][0]['rows'][0];
            self::check(
                $row['credential_digest'] === $digest && $row['revision'] === 1 && $row['url'] === $uncertain['url'],
                'Lost acknowledgement did not follow a committed write.',
            );
            self::check($this->request('GET', '/ready')[0] === 200, 'Lost response broke readiness.');
            [$status, $lookup] = $this->request('GET', '/api/servers/' . $uncertain['publicId']);
            self::check(
                $status === 200 && $lookup['data']['revision'] === 1 && $lookup['data']['url'] === $uncertain['url'],
                'Committed uncertain registration unavailable.',
            );
            self::check(!str_contains(self::json($lookup), $digest), 'Lookup exposed uncertain digest.');
            self::check(HttpProxy::state($this->statePath)['writes'] === 1, 'Registry replayed an uncertain write.');
            [$status, $body] = $this->request('POST', '/api/servers/register', self::json($uncertain), enrollment: false);
            self::check($status === 200 && $body['data']['revision'] === 2, 'Explicit owner retry failed.');
            $retried = $this->database([$query], true)['results'][0]['rows'][0];
            self::check(
                $retried['credential_digest'] === $digest && $retried['revision'] === 2,
                'Owner retry changed ownership.',
            );
            $hostile = array_replace(
                $uncertain,
                [
                    'apiKey' => str_repeat('12', 32),
                    'url' => 'https://hostile-uncertain.baander.app',
                    'name' => 'Hostile claim',
                ],
            );
            self::check(
                $this->request('POST', '/api/servers/register', self::json($hostile))[0] === 403,
                'Hostile uncertain claim accepted.',
            );
            self::check(
                $this->database([$query], true)['results'][0]['rows'][0] === $retried,
                'Hostile uncertain claim changed row.',
            );
            self::check($this->request('GET', '/ready')[0] === 200, 'Hostile uncertain claim broke readiness.');
            self::check(
                $this->request('GET', '/api/servers/' . $uncertain['publicId'])[1]['data']['revision'] === 2,
                'Hostile uncertain claim changed revision.',
            );
            self::check(HttpProxy::state($this->statePath)['writes'] === 3, 'Uncertain write attempt count mismatch.');
        } finally {
            $this->change(['armed' => false]);
        }
        $ownedQuery = [
            'SELECT public_id, credential_digest, url, name, version, created_ms, updated_ms, last_seen_ms, revision FROM registries WHERE public_id=?',
            'server-one',
        ];
        $before = $this->database([$ownedQuery], true)['results'][0]['rows'][0];
        self::check(
            $this->request('POST', '/api/servers/register', self::json($registration))[0] === 403,
            'Hostile claim accepted.',
        );
        self::check(
            $this->database([$ownedQuery], true)['results'][0]['rows'][0] === $before,
            'Rejected claim changed stored row.',
        );
        $this->database([['UPDATE registries SET last_seen_ms=? WHERE public_id=?', 1, 'server-one']]);
        self::check($this->request('GET', '/api/servers/server-one')[0] === 404, 'Offline metadata exposed.');
        self::check(
            $this->request('POST', '/api/servers/register', self::json($registration))[0] === 403,
            'Offline ownership replaced.',
        );
        self::check(
            $this->request('POST', '/api/servers/register', self::json($owned))[0] === 200,
            'Offline owner heartbeat rejected.',
        );
        self::check(
            $this->request('GET', '/api/servers/server-one')[1]['data']['url'] === $owned['url'],
            'Revived metadata mismatch.',
        );
        $this->change(['closeReadiness' => true]);
        self::check($this->request('GET', '/ready')[0] === 503, 'Closed readiness response accepted.');
        self::check(
            $this->request('GET', '/api/servers/server-one')[0] === 200,
            'A readiness transport failure closed lookups.',
        );
        $this->change(['closeReadiness' => false]);
        self::check($this->request('GET', '/ready')[0] === 200, 'Readiness did not return after a transport failure.');
        $this->stopsDuringReadinessWork();
        [$latchedPort, $latched] = $this->graceful(3000, 'latched', log: 'latched.log');
        [$lost, $restored] = [$this->logCount('Readiness lost: '), $this->logCount('Readiness restored.')];
        $this->change(['malformedReadiness' => true]);
        self::check($this->request('GET', '/ready')[0] === 503, 'Malformed readiness accepted.');
        self::check($this->logCount('Readiness lost: ') === $lost + 1, 'Lost readiness did not log one line.');
        self::check($this->request('GET', '/api/servers/server-one')[0] === 503, 'Malformed schema allowed lookup.');
        self::check($this->request('GET', '/ready', port: $latchedPort)[0] === 503, 'Malformed readiness accepted.');
        $start = microtime(true);
        $latched->signal(SIGTERM);
        self::check(
            $latched->wait(2) === 0 && microtime(true) - $start < 1,
            'Registry with lost readiness took a second or more to stop.',
        );
        // The instance answered several readiness requests; only state changes are logged.
        self::check(
            $this->logLines('latched.log') === [
                'Registry API listening on 127.0.0.1:' . $latchedPort . '.',
                'Readiness lost: Registry table is incompatible.',
                'Registry API stopping.',
            ],
            'Registry log is not one line per state change: ' . implode(' | ', $this->logLines('latched.log')),
        );
        $this->noSecrets(file_get_contents($this->directory . '/latched.log'));
        $this->change(['malformedReadiness' => false]);
        $this->lookupRecovers('Malformed schema did not recover without a readiness request.');
        self::check($this->logCount('Readiness restored.') === $restored + 1, 'Restored readiness did not log one line.');
        self::check($this->logCount('Readiness lost: ') === $lost + 1, 'Lost readiness logged more than once.');
        self::check($this->request('GET', '/ready')[0] === 200, 'Malformed schema did not recover.');
        $checksum = $this->database(['SELECT checksum FROM schema_migrations'], true)['results'][0]['rows'][0]['checksum'];
        $this->database([['UPDATE schema_migrations SET checksum=?', 'incompatible']]);
        foreach ([
            ['GET', '/ready', null],
            ['GET', '/api/servers/server-one', null],
            ['POST', '/api/servers/register', $encoded],
        ] as [$method, $target, $body]) {
            self::check($this->request($method, $target, $body)[0] === 503, 'Incompatible schema accepted traffic.');
        }
        $this->database([['UPDATE schema_migrations SET checksum=?', $checksum]]);
        self::check(
            $this->request('GET', '/ready')[0] === 200 && $this->request('GET', '/api/servers/server-one')[0] === 200,
            'Schema recovery failed.',
        );
        [$port, $process] = $this->graceful(3000, 'default-budget', null, null);
        $this->change(['delay' => 2.5, 'arrivals' => 0]);
        $uncertainRegistration = array_replace($registration, ['publicId' => 'default-timeout-uncertain']);
        $result = $this->request(
            'POST',
            '/api/servers/register',
            self::json($uncertainRegistration),
            $port,
        );
        self::check(HttpProxy::state($this->statePath)['arrivals'] > 0, 'Default timeout never reached database.');
        self::check(
            $result[0] === 503 && ($result[2]['retry-after'] ?? null) === '1',
            'Default timeout disconnected or did not return 503.',
        );
        $this->change(['delay' => 0]);
        $process->signal(SIGTERM);
        self::check($process->wait(3) === 0, 'Default-budget instance did not stop.');
        $this->waitingRequests($registration);
        [$port, $process] = $this->graceful(500, 'deadline', 100);
        $this->change(['delay' => 0.3, 'arrivals' => 0]);
        $start = microtime(true);
        $expiredRegistration = array_replace($registration, ['publicId' => 'expired-unacknowledged']);
        $result = $this->request(
            'POST',
            '/api/servers/register',
            self::json($expiredRegistration),
            $port,
        );
        self::check(
            $result[0] === 503 && ($result[2]['retry-after'] ?? null) === '1',
            'Overall deadline acknowledged pending write.',
        );
        self::check(HttpProxy::state($this->statePath)['arrivals'] > 0, 'Deadline never reached database.');
        self::check(microtime(true) - $start < 0.8, 'Overall request deadline exceeded.');
        $this->change(['delay' => 0]);
        // The deadline closed the uncertain database connection. Readiness must now finish within
        // 75 ms of accepting its connection (the 100 ms deadline less the 25 ms kept for the
        // response), client handshake and a new database connection included. Startup readiness
        // waited for the same cold connection, so recovery waits the same way.
        $this->ready($port, failure: 'Deadline instance did not recover.');
        $process->signal(SIGTERM);
        self::check($process->wait(2) === 0, 'Deadline instance did not stop.');
        // The default two-second budget leaves the write time to commit on a slow disk after the delay.
        [$port, $process] = $this->graceful(3000, 'drain', null, null);
        $this->change(['delay' => 0.25, 'arrivals' => 0]);
        $drainedRegistration = array_replace($registration, ['publicId' => 'drained-commit']);
        $write = $this->async(self::json($drainedRegistration), $port);
        $this->waitState(static fn(array $state): bool => $state['arrivals'] > 0);
        $process->signal(SIGTERM);
        $result = $this->await($write);
        self::check($result[0] === 200, 'Graceful drain lost committed response, with status ' . $result[0] . '.');
        self::check($process->wait(3) === 0, 'Graceful drain did not stop.');
        $this->change(['delay' => 0]);
        self::check($this->request('GET', '/api/servers/drained-commit')[0] === 200, 'Drained commit unavailable.');
        [$port, $process] = $this->graceful(50, 'forced-drain');
        $this->change(['delay' => 0.8, 'arrivals' => 0]);
        $forcedRegistration = array_replace($registration, ['publicId' => 'forced-unacknowledged']);
        $write = $this->async(self::json($forcedRegistration), $port);
        $this->waitState(static fn(array $state): bool => $state['arrivals'] > 0);
        $start = microtime(true);
        $process->signal(SIGTERM);
        self::check($process->wait(2) === 0 && microtime(true) - $start < 1, 'Forced shutdown exceeded grace.');
        $acknowledged = false;
        try {
            $acknowledged = $this->await($write, 2)[0] === 200;
        } catch (\RuntimeException) {
            // Cutoff can close an unfinished response before HTTP framing exists.
        }
        self::check(!$acknowledged, 'Cutoff acknowledged an unfinished commit.');
        $this->change(['delay' => 0]);
        $db->signal(SIGTERM);
        $db->wait(5);
        [$status, $body, $headers] = $this->request('GET', '/api/servers/server-one');
        self::check(
            $status === 503 && ($headers['retry-after'] ?? null) === '1' && !isset($body['url']),
            'Database outage returned stale metadata.',
        );
        self::check(
            $this->request('GET', '/ready')[0] === 503 && $this->request('GET', '/health')[0] === 200,
            'Outage readiness/liveness mismatch.',
        );
        $pending = $this->socket($this->port);
        fwrite($pending, "GET /health HTTP/1.1\r\n");
        $start = microtime(true);
        $api->signal(SIGTERM);
        self::check($api->wait(3) === 0 && microtime(true) - $start < 3, 'API shutdown exceeded bound.');
        stream_set_timeout($pending, 1);
        self::check(fread($pending, 1) === '' && feof($pending), 'Shutdown retained incomplete session.');
        fclose($pending);
    }

    /**
     * Requests that find both database connections taken by writes, which the proxy holds until
     * it is told to go on. A budget of five seconds for the database leaves the writes time to
     * commit on a slow disk afterwards.
     *
     * @param array<string,mixed> $registration
     */
    private function waitingRequests(array $registration): void
    {
        $get = static fn(string $target): string => "GET {$target} HTTP/1.1\r\nHost: api.registry.baander.app\r\n\r\n";
        $lookup = $get('/api/servers/server-one');
        $hold = function (int $port, string ...$names) use ($registration): array {
            $this->change(['holdWrites' => true, 'arrivals' => 0]);
            $writes = [];
            foreach ($names as $name) {
                $body = self::json(array_replace($registration, ['publicId' => $name]));
                $writes[] = $this->async($body, $port);
            }
            $this->waitState(static fn(array $state): bool => $state['arrivals'] >= count($names));
            return $writes;
        };
        $commit = function (array $writes): void {
            $this->change(['holdWrites' => false]);
            foreach ($writes as $write) {
                $status = $this->await($write)[0];
                self::check($status === 200, 'In-flight capacity write failed with status ' . $status . '.');
            }
        };
        $refused = static fn(string $reason): array => [503, ['error' => $reason]];

        // Half of the eight sessions may use the database: two hold its connections, two wait.
        [$port, $process] = $this->graceful(5000, 'capacity', 10000, 5000, sessions: 8);
        $writes = $hold($port, 'capacity-0', 'capacity-1');
        $waiting = [$this->send($lookup, $port), $this->send($get('/ready'), $port)];
        [$status, $body, $headers] = $this->request('GET', '/api/servers/server-one', port: $port);
        self::check(
            [$status, $body] === $refused('Database request capacity exhausted.') && ($headers['retry-after'] ?? null) === '1',
            'A full queue accepted a lookup.',
        );
        self::check($this->request('GET', '/health', port: $port)[0] === 200, 'A full queue broke liveness.');
        $commit($writes);
        [[$status, $body], $ready] = array_map($this->answer(...), $waiting);
        self::check($status === 200 && $body['data']['publicId'] === 'server-one', 'A lookup was refused instead of waiting for a connection.');
        self::check($ready === [200, ['data' => ['ready' => true]]], 'Readiness was refused instead of waiting for a connection.');

        // The queue has room for two: the last two lookups fit only when all three clients before
        // them have lost their place.
        $writes = $hold($port, 'capacity-0', 'capacity-1');
        $left = array_replace($registration, ['publicId' => 'left-the-queue']);
        $body = self::json($left);
        $wire = "POST /api/servers/register HTTP/1.1\r\nHost: api.registry.baander.app\r\nContent-Length: " . strlen($body) . "\r\n";
        foreach ($this->headers('POST', '/api/servers/register', $body, true) as $name => $value) {
            $wire .= $name . ': ' . $value . "\r\n";
        }
        foreach ([$wire . "\r\n" . $body, $lookup, $get('/ready')] as $request) {
            $this->send($request, $port) |> fclose(...);
            // An answered request shows that the server has seen the one before it leave.
            self::check($this->request('GET', '/health', port: $port)[0] === 200, 'A client that left the queue broke liveness.');
        }
        $waiting = [$this->send($lookup, $port), $this->send($lookup, $port)];
        // Bytes after the request, in a TLS record of their own, do not end the wait.
        foreach ($waiting as $socket) {
            self::check(fwrite($socket, 'x') === 1, 'Raw TLS request write failed.');
        }
        // An answered request shows that the two before it have been read.
        self::check($this->request('GET', '/health', port: $port)[0] === 200, 'Waiting requests broke liveness.');
        $commit($writes);
        foreach ($waiting as $socket) {
            self::check($this->answer($socket)[0] === 200, 'A client that left kept its place in the queue, or one that stayed lost it.');
        }
        self::check(HttpProxy::state($this->statePath)['arrivals'] === 2, 'The write of a client that left the queue was sent.');
        self::check($this->request('GET', '/api/servers/left-the-queue', port: $port)[0] === 404, 'A client that left the queue was registered.');

        // The readiness answer arrives first and would pass its connection on to the lookup.
        $this->change(['malformedReadiness' => true, 'readinessDelay' => 0.4]);
        $writes = $hold($port, 'capacity-0');
        $ready = $this->send($get('/ready'), $port);
        $this->waitState(static fn(array $state): bool => $state['arrivals'] >= 2);
        $waiting = $this->send($lookup, $port);
        self::check($this->answer($ready)[0] === 503, 'Malformed readiness accepted.');
        self::check($this->answer($waiting) === $refused('Registry schema is not ready.'), 'A waiting lookup passed the closed readiness gate.');
        $commit($writes);
        $this->change(['malformedReadiness' => false, 'readinessDelay' => 0]);
        $this->ready($port);

        $writes = $hold($port, 'capacity-0', 'capacity-1');
        $waiting = [$this->send($lookup, $port), $this->send($get('/ready'), $port)];
        self::check($this->request('GET', '/health', port: $port)[0] === 200, 'Waiting requests broke liveness.');
        $process->signal(SIGTERM);
        foreach ($waiting as $socket) {
            self::check($this->answer($socket) === $refused('Registry is shutting down.'), 'Shutdown did not answer a waiting request.');
        }
        $commit($writes);
        self::check($process->wait(3) === 0, 'Capacity instance did not stop.');
    }

    /**
     * SIGTERM reaches the readiness coroutine while its database request is held. The 5 s
     * database deadline outlasts the 1 s bound, so only stop() can end the request in time.
     */
    private function stopsDuringReadinessWork(): void
    {
        [$port, $probing] = $this->graceful(3000, 'probe-stop', databaseDeadline: 5000, log: 'probe-stop.log');
        $this->change(['malformedReadiness' => true]);
        self::check($this->request('GET', '/ready', port: $port)[0] === 503, 'Malformed readiness accepted.');
        $this->change(['malformedReadiness' => false, 'readinessDelay' => 5, 'arrivals' => 0]);
        $this->waitState(static fn(array $state): bool => $state['arrivals'] > 0, 3);
        $start = microtime(true);
        $probing->signal(SIGTERM);
        self::check(
            $probing->wait(2) === 0 && microtime(true) - $start < 1,
            'Registry probing lost readiness took a second or more to stop.',
        );
        $this->change(['readinessDelay' => 0]);

        $config = $this->config;
        $config['api']['port'] = Runtime::port();
        $config['database']['deadlineMs'] = 5000;
        $this->change(['hangSchema' => true, 'arrivals' => 0]);
        $starting = $this->launch($config, 'startup-stop', 'startup-stop.log');
        $this->waitState(static fn(array $state): bool => $state['arrivals'] > 0, 5);
        $start = microtime(true);
        $starting->signal(SIGTERM);
        self::check(
            $starting->wait(2) === 0 && microtime(true) - $start < 1,
            'Registry writing its schema took a second or more to stop.',
        );
        $this->change(['hangSchema' => false]);
    }
}

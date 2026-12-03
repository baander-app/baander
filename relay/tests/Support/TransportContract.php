<?php

// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Baander\RegistryTests;

final class TransportContract
{
    public static function main(): void
    {
        $options = getopt('', ['fixture:', 'openssl:']);
        Runtime::requireThat(isset($options['fixture']), '--fixture is required');
        $tool = TlsTool::required($options['openssl'] ?? null);
        $directory = Runtime::temporaryDirectory('baander-registry-tls-');
        $processes = [];
        $stops = [];
        try {
            Tls::authority($directory);
            [$serverKey, $serverCertificate] = Tls::certificate($directory, 'server', 'rqlite.baander.app');
            [$clientKey, $clientCertificate] = Tls::certificate($directory, 'client');
            // The file `openssl rand -hex 32` writes: 64 hexadecimal digits and a newline.
            $password = bin2hex(random_bytes(32));
            file_put_contents($directory . '/password', $password . "\n");
            $events = $directory . '/events';
            file_put_contents($events, '');
            $start = static function (string $name, string $key, string $certificate, bool $legacy = false, ?string $body = null, bool $staticRsa = false) use ($directory, $events, &$processes, &$stops): array {
                $port = Runtime::port();
                $state = $directory . '/' . $name . '-state.json';
                file_put_contents(
                    $state,
                    json_encode([
                        'status' => 200,
                        'delay' => 0,
                        'delayOnce' => false,
                        'body' => $body ?? '{"results":[{"values":[[1]]}]}',
                    ]),
                );
                $ready = $directory . '/' . $name . '-ready';
                $stops[] = $ready . '.stop';
                $configuration = $directory . '/' . $name . '.json';
                file_put_contents(
                    $configuration,
                    json_encode([
                        'port' => $port,
                        'state' => $state,
                        'ready' => $ready,
                        'events' => $events,
                        'key' => $key,
                        'certificate' => $certificate,
                        'ca' => $directory . '/ca.crt',
                        'legacy' => $legacy,
                        'staticRsa' => $staticRsa,
                    ]),
                );
                $process = new Process([PHP_BINARY, __DIR__ . '/transport_fixture.php', $configuration], $directory . '/' . $name . '.log');
                $processes[] = $process;
                $until = microtime(true) + 5;
                while (!is_file($ready)) {
                    Runtime::requireThat($process->poll() === null && microtime(true) < $until, 'TLS fixture failed to start');
                    usleep(10000);
                }
                return [$port, $state];
            };
            [$port, $state] = $start('main', $serverKey, $serverCertificate);
            $config = [
                'url' => 'https://rqlite.baander.app:' . $port,
                'ca' => $directory . '/ca.crt',
                'certificate' => $clientCertificate,
                'key' => $clientKey,
                'passwordFile' => $directory . '/password',
                'deadlineMs' => 250,
            ];
            $readEvents = static fn(): array => array_map(
                static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
                file($events, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
            );
            $requests = static fn(): array => $readEvents()
                |> (static fn(array $events): array => array_filter($events, static fn(array $event): bool => $event['type'] === 'request'))
                |> array_values(...);
            $names = static fn(): array => $readEvents()
                |> (static fn(array $events): array => array_filter($events, static fn(array $event): bool => $event['type'] === 'handshake'))
                |> array_values(...);
            $change = static function (array $changes) use ($state): void {
                $file = fopen($state, 'r+');
                flock($file, LOCK_EX);
                $value = json_decode(stream_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                rewind($file);
                ftruncate($file, 0);
                fwrite($file, json_encode([...$value, ...$changes]));
                fflush($file);
                flock($file, LOCK_UN);
                fclose($file);
            };
            $run = static function (array $expected, int $count = 1, bool $ordered = false) use (&$config, $directory, $options, $password): void {
                file_put_contents($directory . '/config.json', json_encode($config));
                $result = Runtime::run([$options['fixture'], $directory . '/config.json', (string) $count], null, 5);
                Runtime::requireThat($result['code'] === 0, 'Transport fixture failed: ' . $result['stdout'] . $result['stderr']);
                $diagnostic = $result['stdout'] . $result['stderr'];
                Runtime::requireThat(
                    !str_contains($diagnostic, $password) && !str_contains($diagnostic, base64_encode('registry:' . $password)),
                    'Transport leaked credentials',
                );
                $actual = explode("\n", trim($result['stdout']));
                if (!$ordered) {
                    sort($actual);
                    sort($expected);
                }
                Runtime::requireThat($actual === $expected, 'Unexpected transport results: ' . $diagnostic);
            };
            $run(['200']);
            Runtime::requireThat(array_column($names(), 'name') === ['rqlite.baander.app'], 'TLS SNI mismatch');
            $first = $requests()[0];
            Runtime::requireThat(
                $first['target'] === '/db/query?level=linearizable&associative' && $first['authorization'] === 'Basic ' . base64_encode('registry:' . $password) && $first['peer'],
                'Mutual TLS/authenticated target mismatch',
            );
            $change(['delay' => 0.6]);
            $begin = microtime(true);
            $run(['503', '503'], 2);
            Runtime::requireThat(microtime(true) - $begin < 1.5, 'Pool saturation/deadline exceeded bound');
            $change(['delay' => 0.6, 'delayOnce' => true]);
            $run(['503', '200'], -2);
            $before = $names() |> count(...);
            $run(['200', '200'], -2);
            Runtime::requireThat($names() |> count(...) === $before + 1, 'Sequential requests did not reuse TLS connection');
            $healthyBody = json_encode(['results' => [[
                'types' => [
                    'public_id' => 'text',
                    'url' => 'text',
                    'name' => 'text',
                    'version' => 'text',
                    'updated_ms' => 'integer',
                    'last_seen_ms' => 'integer',
                    'revision' => 'integer',
                ],
                'rows' => [[
                    'public_id' => 'rotation-fixture',
                    'url' => 'https://rotation.baander.app',
                    'name' => 'Rotation fixture',
                    'version' => '1.0.0',
                    'updated_ms' => 2000,
                    'last_seen_ms' => 2000,
                    'revision' => 1,
                ]],
            ]]]);
            [$healthyPort] = $start('healthy', $serverKey, $serverCertificate, false, $healthyBody);
            $config['additionalUrls'] = ['https://rqlite.baander.app:' . $healthyPort];
            $config['rotateOnError'] = true;
            $change(['body' => '{"results":[],"error":"leadership lost while committing log"}']);
            $before = $requests() |> count(...);
            $run(['503', '200'], -2, true);
            $arrivals = array_slice($requests(), $before);
            Runtime::requireThat(
                array_column($arrivals, 'port') === [$port, $healthyPort]
                    && array_column($arrivals, 'target') === [
                        '/db/request?transaction&level=linearizable&associative',
                        '/db/query?level=linearizable&associative',
                    ],
                'Uncertain write replayed or lookup did not rotate',
            );
            unset($config['additionalUrls'], $config['rotateOnError']);
            $change(['status' => 301]);
            $run(['503']);
            $change(['status' => 200, 'body' => 'not-json']);
            $run(['503']);
            // A chunk-size line that never ends must fail the read long before the deadline.
            $change(['wire' => "HTTP/1.1 200 Fixture\r\nTransfer-Encoding: chunked\r\n\r\n1;" . str_repeat('a', 65536)]);
            $config['deadlineMs'] = 5000;
            $begin = microtime(true);
            $run(['503']);
            Runtime::requireThat(microtime(true) - $begin < 2, 'An unterminated response chunk line held the database read.');
            $config['deadlineMs'] = 250;
            $change(['wire' => null]);
            $change(['body' => '{"results":[]}']);
            $config['url'] = 'https://wrong.registry.baander.app:' . $port;
            $before = $requests() |> count(...);
            $run(['503']);
            Runtime::requireThat($requests() |> count(...) === $before, 'Wrong TLS hostname reached authenticated HTTP');
            $config['url'] = 'https://rqlite.baander.app:' . $port;
            $change(['body' => '{"results":[{"values":[[1]]}]}']);
            $rejected = static function (string $label, array $changes) use (&$config, $requests, $run): void {
                $previous = $config;
                $before = $requests() |> count(...);
                $config = [...$config, ...$changes];
                try {
                    $run(['503', '503'], -2, true);
                    Runtime::requireThat($requests() |> count(...) === $before, $label . ' reached authenticated HTTP');
                } finally {
                    $config = $previous;
                }
                $run(['200']);
                Runtime::requireThat($requests() |> count(...) === $before + 1, $label . ' prevented healthy recovery');
            };
            mkdir($directory . '/unrelated');
            Tls::authority($directory . '/unrelated');
            $rejected('Untrusted server chain', ['ca' => $directory . '/unrelated/ca.crt']);
            [$rogueKey, $rogueCert] = Tls::certificate($directory . '/unrelated', 'untrusted-client');
            $rejected('Untrusted client chain', ['certificate' => $rogueCert, 'key' => $rogueKey]);
            [$expiredKey, $expiredCert] = Tls::certificate($directory, 'expired-server', 'rqlite.baander.app', true);
            $check = Runtime::run(['openssl', 'x509', '-in', $expiredCert, '-checkend', '0', '-noout']);
            Runtime::requireThat($check['code'] === 1, 'Expired certificate fixture is still valid');
            [$expiredPort] = $start('expired', $expiredKey, $expiredCert);
            $rejected('Expired server certificate', ['url' => 'https://rqlite.baander.app:' . $expiredPort]);
            [$legacyPort] = $start('legacy', $serverKey, $serverCertificate, true);
            $context = stream_context_create(['ssl' => [
                'cafile' => $directory . '/ca.crt',
                'local_cert' => $clientCertificate,
                'local_pk' => $clientKey,
                'peer_name' => 'rqlite.baander.app',
                'verify_peer' => true,
                'verify_peer_name' => true,
                'ciphers' => 'DEFAULT:@SECLEVEL=0',
                'security_level' => 0,
            ]]);
            $control = stream_socket_client('tcp://127.0.0.1:' . $legacyPort, $error, $message, 2, STREAM_CLIENT_CONNECT, $context);
            Runtime::requireThat($control !== false, 'Legacy TLS control failed to connect');
            try {
                stream_set_timeout($control, 2);
                Runtime::requireThat(
                    stream_socket_enable_crypto($control, true, STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT) === true,
                    'Legacy TLS control handshake failed',
                );
                Runtime::requireThat(
                    stream_get_meta_data($control)['crypto']['protocol'] === 'TLSv1.1',
                    'Legacy TLS control protocol mismatch',
                );
            } finally {
                fclose($control);
            }
            $rejected('TLS 1.1 protocol', ['url' => 'https://rqlite.baander.app:' . $legacyPort]);
            [$staticRsaPort] = $start('static-rsa', $serverKey, $serverCertificate, staticRsa: true);
            $control = stream_socket_client('tcp://127.0.0.1:' . $staticRsaPort, $error, $message, 2, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => [
                'cafile' => $directory . '/ca.crt',
                'local_cert' => $clientCertificate,
                'local_pk' => $clientKey,
                'peer_name' => 'rqlite.baander.app',
                'verify_peer' => true,
                'verify_peer_name' => true,
                'ciphers' => 'AES128-GCM-SHA256',
            ]]));
            Runtime::requireThat($control !== false, 'Static-RSA TLS control failed to connect');
            try {
                stream_set_timeout($control, 2);
                Runtime::requireThat(
                    stream_socket_enable_crypto($control, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT) === true
                        && stream_get_meta_data($control)['crypto']['cipher_name'] === 'AES128-GCM-SHA256',
                    'Static-RSA TLS control did not negotiate static-RSA key exchange',
                );
            } finally {
                fclose($control);
            }
            $rejected('Static-RSA key exchange', ['url' => 'https://rqlite.baander.app:' . $staticRsaPort]);
            // Returns the group the database client negotiated with a peer limited to $groups,
            // after each control client got its expected answer from that peer.
            $negotiated = static function (string $name, string $groups, array $controls, array $peerOptions = []) use ($tool, $directory, $serverKey, $serverCertificate, &$config, $run): ?string {
                $port = Runtime::port();
                $log = $directory . '/' . $name . '-peer.log';
                $peer = $tool->peer($port, $serverCertificate, $serverKey, $groups, count($controls) + 1, $log, $peerOptions);
                $previous = $config;
                try {
                    // The first control connects, which also shows the peer is listening.
                    $until = microtime(true) + 5;
                    foreach ($controls as [$offered, $clientOptions, $expected]) {
                        while ($tool->negotiate($port, 'rqlite.baander.app', $directory . '/ca.crt', $offered, $clientOptions) !== $expected) {
                            Runtime::requireThat($peer->poll() === null && microtime(true) < $until, 'TLS peer ' . $name . ' failed its control with ' . $offered);
                            usleep(20000);
                        }
                    }
                    $body = '{"results":[{"values":[[1]]}]}';
                    $peer->send('HTTP/1.1 200 OK' . "\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
                    $config['url'] = 'https://rqlite.baander.app:' . $port;
                    $run(['200']);
                    Runtime::requireThat($peer->wait(5) === 0, 'TLS peer ' . $name . ' did not finish after the database client.');
                    return TlsTool::peerGroup($log);
                } finally {
                    $config = $previous;
                    $peer->close(false);
                }
            };
            // This peer lists X25519 first in one tuple and follows the client's order, so the
            // hybrid group is negotiated only with a client that offers it first.
            Runtime::requireThat(
                $negotiated('hybrid', 'X25519:' . TlsTool::HYBRID, [
                    [TlsTool::HYBRID, ['-tls1_3'], TlsTool::HYBRID],
                    ['X25519:' . TlsTool::HYBRID, ['-tls1_3'], 'X25519, 253 bits'],
                ]) === TlsTool::HYBRID,
                'Database client did not negotiate the hybrid group with a peer that offers it.',
            );
            Runtime::requireThat(
                $negotiated('classical', 'X25519', [
                    ['X25519', ['-tls1_3'], 'X25519, 253 bits'],
                    [TlsTool::HYBRID, ['-tls1_3'], null],
                ]) === 'ecdh_x25519',
                'Database client did not fall back to X25519 with a peer that lacks the hybrid group.',
            );
            Runtime::requireThat(
                $negotiated('tls12', 'X25519', [
                    ['X25519', ['-tls1_2'], 'X25519, 253 bits'],
                    ['X25519', ['-tls1_3'], null],
                ], ['-tls1_2']) === 'ecdh_x25519',
                'Database client refused a TLS 1.2 peer with an ECDHE suite.',
            );
            echo "PASS: native TLS authentication/SNI, saturation/deadline, same-pool reconnect/keepalive, "
                . "observed-error rotation without replay, redirect, malformed response, bounded response reads, "
                . "hostname verification, "
                . "untrusted server/client chains, expired server certificate, TLS 1.1 and static-RSA rejection with positive controls, "
                . "hybrid key exchange with a peer that offers it, X25519 with a peer that lacks it, a TLS 1.2 ECDHE peer, "
                . "credential redaction and healthy recovery.\n";
        } finally {
            foreach ($stops as $stop) {
                file_put_contents($stop, 'stop');
            }
            foreach (array_reverse($processes) as $process) {
                $process->wait(3);
                $process->close();
            }
            Runtime::removeTree($directory);
        }
    }
}

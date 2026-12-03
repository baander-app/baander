<?php

// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Baander\RegistryTests;

final class EncryptedBackupContract
{
    private const string POST_QUANTUM = 'mlkem768x25519';
    private const string HARDWARE_POST_QUANTUM = 'mlkem768p256tag';
    /**
     * The fixed public key of the test identity in age's source tree
     * (tag/internal/age-plugin-tagtest): ML-KEM-768 with P-256, the type a
     * hardware-held key presents. No identity for it exists here.
     */
    private const string HARDWARE_RECIPIENT = 'age1tagpq14h4z7cks9sxftfc8tq4xektt4854ur9rv76tvujdvtzk2fmyywkvh9z2emz3x4epvhz7qdt2v7uksyyq2cdzf3k04n'
        . 'y0g5sc3u4heqh3r9v4cnwhfjw0a2azpgmnk9xk02wvywt5szcq6q3jvwsjxvkn3tsk52vqjczdcvc398ym4j6cvqas4w99gkgt7u'
        . 'r3fmt4g873phr23tgxw3f7wgsz9zxz7m8cp27vpq3h5vc8nssjemtr2etmtmqkg4fzn2u9x9zvtysuya5yrytgx482ftx9864h8a'
        . '6pprarxd3d0qe8nw2at5ekg3tsahtef7kawasxjamyckw2ans6v933vuypcfrra32f89r2v72mka9hhc55s49xe2khfsq7w9r2zy'
        . 'nuzfx4fg6v7jjncsc87rw2yy8qp8hr27edus6zw5xd6m3hax2nxhl2dys9792z3wp5c034sfkrxe86guj7pfdh7sytzrufl9euhu'
        . 'hyf9w6c7z2nwf7v5v8f2s4gplgvfx4jj4le22k2qn242qkqkcwx7llfyrct7jm2wcv0ytypeh6h93ezgtd7q6zr428qze3dec5jx'
        . 'lc5xxjetyephp42fljft3s02p0570kjwyfeyjcnks2vglkvyus5g9l4z6m0gf8wu22ygfm40028txwjlxvvgnn7c36z783c6tmc9'
        . 'k5nef8nucj6u3ustff5vhtnzhnscsvsz79wzrkv3sujtntx4wezucy6lp49flmnyydn3khk2xsesw0ekn4u44nzqw2g2rjyrrl7c'
        . 'rshlzttgpe0jvqycjzp9kmtz23t3yu0w9j4n344nnrf88k2jqqfpjxte38pcn0epr879pqsuvajxrkmsas89pvfrzwcewneujn08'
        . 'guj5pvvrtn5hzzg2y6u4wwjqqxx4x8w65yc4dchf750dft8kgcttt2f6j0j5v8s7tkaua78tte7artdfar544vl0rau79h95mc4g'
        . 'hp887z82s6rq93txpkvan86n963kagqkldngnkjcn28zdrh38vdxj002zqs9mx7zjvg3ynzdfhfakkynt9fyqpaxpsdrsqrycuhw'
        . '5ykwgjz6wldef7xtu6p689234hstxe7v8e5422f2dy8ystn57z3fvy9yfrm4t3lye6ejk5n6x8zqexmql7lx965xcxuuy38xzyt8'
        . 'j9qprnwgfqgx54l4tnjdpzdde6xgmwtnpkfwvyr7rkgnavvjn6a3e56wtvjx3evmhjjxvukpq5zqrj0s4sntkz3yeszs5dty8q0q'
        . '6m7dgp6mjpvaer0c4343g72eycfqzkjupeaemh0n8e935hqs8fh3jgk7fzyxctzuqlx6d2q9jaf8r9wu4sjxj5w6ppw7m9c3hxrz'
        . 'pcv2uek3kxnndgf2hd99q9v2ux8pjkv29ntslvnvhy09dvcy9578rt89gf4cj4cu79zjxtlj3dpct6rjme02zj3qspsade96njkk'
        . 'ufu9zuq2lk3qwvddpxjkqm2hnpqwck54zug7ctvkgvk325lwkg4q5rf73zkgys5e9y8jqc96ntdyl4r78lgtw4k5uljk5ttf46s3'
        . 'gc0rq0jwmddnxt875twwq92505zh3zkse5ag2dhjjxyfzkn7xv3j0kv9r3jzpvgep8fq6z8mar509u4fvnhvthp2ah0r45lsyq0m'
        . 'm6fwkcs30v8k9wzvgt6uvcty6qsjvarjs3htym69zu43m4jd3k4tllrr8c05v6p6spuhup4hkk2p9fp9lxafe3pntcn4nk83gzhj'
        . 'jpcjwyg7jcyz5uancu0fakgz27up7ymzp2xv3sqyqewkkqynskw9qkvysrncxj0cy7dt6q8dsseuwmc2urfmcvkykf82wfa54t85'
        . 'hqx8gywhmhzunm2x0d66a4pwl0xl78fhkces5dpq8pfnp35m5a3u8vdam64zx5s5x9cmnrx3zr066f4f8hlecqnq2fd5quw79ljg'
        . '3q5nvs6ggmm4gkc';

    /**
     * @param list<string> $argv
     * @param array<string,string>|null $env
     */
    private static function command(array $argv, ?string $input = null, ?array $env = null): string
    {
        $result = Runtime::run($argv, $input, 60, $env);
        Runtime::requireThat($result['code'] === 0, 'Backup fixture command failed: ' . implode(' ', $argv) . "\n" . substr($result['stderr'], -4096));
        return $result['stdout'];
    }

    /** @return array<string, mixed> */
    private static function status(string $fixture): array
    {
        return json_decode(file_get_contents($fixture . '/status.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function stanzaTypes(string $cipher): array
    {
        $header = strstr($cipher, "\n--- ", true);
        Runtime::requireThat($header !== false, 'Object has no age header.');
        preg_match_all('/^-> (\S+)/m', $header, $matches);
        return $matches[1];
    }

    /**
     * The image's curl, with its default groups, completes a TLS 1.3 handshake with a server that
     * accepts only X25519MLKEM768. The same request restricted to X25519 has to fail, or the
     * server accepted a classical group and the first request proved nothing.
     */
    private static function requireHybridKeyExchange(string $fixture, string $key, string $cert): void
    {
        $port = Runtime::port();
        $server = new Process(
            ['openssl', 's_server', '-accept', '127.0.0.1:' . $port, '-key', $key, '-cert', $cert, '-tls1_3', '-groups', 'X25519MLKEM768', '-www'],
            $fixture . '/hybrid-server.log',
        );
        try {
            $deadline = microtime(true) + 10;
            while (($socket = @stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.2)) === false) {
                Runtime::requireThat($server->poll() === null, 'Hybrid-only TLS server exited: ' . file_get_contents($fixture . '/hybrid-server.log'));
                Runtime::requireThat(microtime(true) < $deadline, 'Hybrid-only TLS server did not start.');
                usleep(50000);
            }
            fclose($socket);
            $request = ['curl', '--disable', '--silent', '--show-error', '--noproxy', '*', '--cacert', $cert, '--max-time', '10', '--output', '/dev/null', 'https://127.0.0.1:' . $port . '/'];
            $hybrid = Runtime::run($request);
            Runtime::requireThat($hybrid['code'] === 0, 'curl did not complete a hybrid key exchange with its default groups: ' . $hybrid['stderr']);
            Runtime::requireThat(Runtime::run([...$request, '--curves', 'X25519'])['code'] === 35, 'The hybrid-only server accepted a classical group.');
            echo "PASS: curl completed an X25519MLKEM768-only handshake with its default groups and failed it when restricted to X25519\n";
        } finally {
            $server->close(false);
        }
    }

    public static function snapshot(Cluster $source, int $leader, string $root, string $python, string $coordinator): string
    {
        Runtime::requireThat(class_exists(\SQLite3::class), 'Encrypted recovery requires the SQLite3 extension.');
        $fixture = $root . '/encrypted-backup';
        mkdir($fixture, 0700);
        foreach (['objects', 'objects/registry-backups', 'spool'] as $directory) {
            mkdir($fixture . '/' . $directory, 0700);
        }
        $identities = [self::command(['age-keygen', '-pq']), self::command(['age-keygen', '-pq'])];
        $recipients = $fixture . '/recipients.txt';
        foreach ($identities as $identity) {
            file_put_contents($recipients, self::command(['age-keygen', '-y'], $identity), FILE_APPEND);
        }
        $tlsKey = $fixture . '/s3.key';
        $tlsCert = $fixture . '/s3.crt';
        self::command([
            'openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
            '-keyout', $tlsKey,
            '-out', $tlsCert,
            '-days', '1',
            '-subj', '/CN=backup-fixture.baander.app',
            '-addext', 'subjectAltName=IP:127.0.0.1',
        ]);
        self::requireHybridKeyExchange($fixture, $tlsKey, $tlsCert);
        $port = Runtime::port();
        $environment = [...getenv(), 'RCLONE_CA_CERT' => $tlsCert, 'NO_PROXY' => '*', 'no_proxy' => '*'];
        $rclone = $fixture . '/rclone.conf';
        file_put_contents(
            $rclone,
            "[backup]\ntype = s3\nprovider = Other\nenv_auth = false\n"
                . "access_key_id = disposable-access\nsecret_access_key = disposable-secret\n"
                . "region = us-east-1\nendpoint = https://127.0.0.1:{$port}\nuse_multipart_uploads = false\n",
        );
        chmod($rclone, 0600);
        $curl = $fixture . '/curl.conf';
        file_put_contents(
            $curl,
            implode("\n", [
                'user = "registry:' . $source->databasePassword . '"',
                'cacert = "' . $source->directory . '/node-ca.crt"',
                'cert = "' . $source->clientCert . '"',
                'key = "' . $source->clientKey . '"',
                'resolve = "node-' . $leader . '.rqlite.baander.app:' . $source->httpPorts[$leader] . ':127.0.0.1"',
                'noproxy = "*"',
                '',
            ]),
        );
        chmod($curl, 0600);
        $config = [
            'rqlite_url' => 'https://node-' . $leader . '.rqlite.baander.app:' . $source->httpPorts[$leader],
            'curl_config' => $curl,
            'recipients_file' => $recipients,
            'rclone_config' => $rclone,
            'destination' => 'backup:registry-backups/registry',
            'spool_dir' => $fixture . '/spool',
            'status_file' => $fixture . '/status.json',
            'attempt_timeout_seconds' => 45,
            'max_ciphertext_bytes' => 1048576,
        ];
        $path = $fixture . '/backup.json';
        file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR));
        $service = new Process(
            [
                'rclone', 'serve', 's3', $fixture . '/objects',
                '--addr', '127.0.0.1:' . $port,
                '--auth-key', 'disposable-access,disposable-secret',
                '--cert', $tlsCert,
                '--key', $tlsKey,
            ],
            $fixture . '/s3.log',
            $environment,
        );
        $successes = $downloaded = [];
        try {
            $deadline = microtime(true) + 10;
            while (true) {
                Runtime::requireThat($service->poll() === null, 'TLS S3 fixture exited: ' . file_get_contents($fixture . '/s3.log'));
                $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.2);
                if ($socket !== false) {
                    fclose($socket);
                    break;
                }
                Runtime::requireThat(microtime(true) < $deadline, 'TLS S3 fixture did not start.');
                usleep(50000);
            }
            for ($index = 0; $index < 2; ++$index) {
                if ($index === 1) {
                    file_put_contents($recipients, self::HARDWARE_RECIPIENT . "\n", FILE_APPEND);
                }
                self::command([$python, $coordinator, 'once', '--config', $path], env: $environment);
                $status = self::status($fixture);
                Runtime::requireThat($status['latest_attempt']['outcome'] === 'success', 'Encrypted capture failed.');
                self::command([$python, $coordinator, 'health', '--config', $path], env: $environment);
                $successes[] = $status['last_success'];
                Runtime::requireThat(count(scandir($fixture . '/spool')) === 2, 'Completed capture retained spool artifacts.');
            }
            Runtime::requireThat($successes[0]['object_key'] !== $successes[1]['object_key'], 'Historical objects collided.');
            file_put_contents($recipients, self::command(['age-keygen', '-y'], self::command(['age-keygen'])), FILE_APPEND);
            $refusal = Runtime::run([$python, $coordinator, 'once', '--config', $path], timeout: 60, env: $environment);
            $status = self::status($fixture);
            Runtime::requireThat(
                $refusal['code'] === 1 && $status['latest_attempt']['outcome'] === 'failed'
                    && str_contains($status['latest_attempt']['error'], 'X25519') && $status['last_success'] === $successes[1],
                'A classical recipient added to the recipients file did not stop the next attempt with its type recorded.',
            );
            $listing = self::command(
                ['rclone', '--config', $rclone, 'lsjson', 'backup:registry-backups/registry'],
                env: $environment,
            ) |> (static fn(string $json): array => json_decode($json, true, flags: JSON_THROW_ON_ERROR));
            $names = array_column($listing, 'Name');
            sort($names);
            $expected = array_map(static fn(array $success): string => basename($success['object_key']), $successes);
            sort($expected);
            Runtime::requireThat($names === $expected, 'TLS storage history differs from published status.');
            foreach ($successes as $index => $success) {
                $target = $fixture . '/download-' . $index . '.sqlite.age';
                self::command(['rclone', '--config', $rclone, 'copyto', 'backup:' . $success['object_key'], $target], env: $environment);
                $cipher = file_get_contents($target);
                Runtime::requireThat(
                    str_starts_with($cipher, "age-encryption.org/v1\n") && !str_contains($cipher, "SQLite format 3\0"),
                    'Object is not encrypted age ciphertext.',
                );
                Runtime::requireThat(hash('sha256', $cipher) === $success['sha256'], 'Ciphertext digest differs from published status.');
                Runtime::requireThat(
                    self::stanzaTypes($cipher) === [self::POST_QUANTUM, self::POST_QUANTUM, ...($index === 1 ? [self::HARDWARE_POST_QUANTUM] : [])],
                    'Object is not encrypted to exactly the post-quantum recipients of its attempt.',
                );
                $downloaded[] = $target;
            }
        } finally {
            $service->close(false);
        }
        $recovery = $fixture . '/recovery';
        mkdir($recovery, 0700);
        $private = $recovery . '/identity.txt';
        $second = $recovery . '/second-identity.txt';
        $wrong = $recovery . '/wrong-identity.txt';
        foreach ([[$private, $identities[0]], [$second, $identities[1]], [$wrong, self::command(['age-keygen', '-pq'])]] as [$file, $identity]) {
            file_put_contents($file, $identity);
            chmod($file, 0600);
        }
        $damaged = file_get_contents($downloaded[0]);
        $damaged[strlen($damaged) - 1] = chr(ord($damaged[strlen($damaged) - 1]) ^ 1);
        $modified = $recovery . '/modified.sqlite.age';
        file_put_contents($modified, $damaged);
        $rejectedCases = [
            ['wrong-identity', $wrong, $downloaded[0]],
            ['modified', $private, $modified],
        ];
        foreach ($rejectedCases as [$label, $key, $cipher]) {
            $rejected = $recovery . '/' . $label . '.sqlite';
            $result = Runtime::run(['age', '--decrypt', '--identity', $key, '--output', $rejected, $cipher], timeout: 10);
            Runtime::requireThat($result['code'] !== 0, 'Rejected ciphertext was accepted: ' . $label);
            if (file_exists($rejected)) {
                unlink($rejected);
            }
        }
        $recovered = [];
        foreach ($downloaded as $index => $cipher) {
            $target = $recovery . '/verified-' . $index . '.sqlite';
            self::command(['age', '--decrypt', '--identity', $private, '--output', $target, $cipher]);
            Runtime::requireThat(
                self::command(['age', '--decrypt', '--identity', $second, $cipher]) === file_get_contents($target),
                'The second recovery identity did not decrypt the same snapshot.',
            );
            $database = new \SQLite3($target, SQLITE3_OPEN_READONLY);
            try {
                Runtime::requireThat($database->querySingle('PRAGMA integrity_check') === 'ok', 'Decrypted snapshot failed integrity check.');
                $rows = [];
                foreach ([RestoreContract::REGISTRY_QUERY, RestoreContract::MIGRATION_QUERY] as $query) {
                    $result = $database->query($query);
                    $values = [];
                    Runtime::requireThat($result !== false, 'Recovered snapshot query failed.');
                    while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                        $values[] = $row;
                    }
                    $rows[] = $values;
                    $result->finalize();
                }
                $recovered[] = $rows;
            } finally {
                $database->close();
            }
        }
        Runtime::requireThat($recovered[0] === $recovered[1], 'Historical captures changed source rows.');
        echo "PASS: post-quantum encrypted TLS S3 history, refused classical recipient, independent hashes, offline recovery with each identity and wrong identity/tamper rejection\n";
        return file_get_contents($recovery . '/verified-0.sqlite');
    }
}

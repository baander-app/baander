<?php

// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Baander\RegistryTests;

final class BackupContract
{
    public static function run(string $python, string $coordinator): int
    {
        $fixture = new BackupFixture($python, $coordinator);
        $checks = 0;
        try {
            $check = static function (bool $condition, string $message) use (&$checks): void {
                Runtime::requireThat($condition, $message);
                ++$checks;
            };
            $check($fixture->invoke(command: 'health')['code'] === 1, 'Empty status was healthy.');
            $recipients = $fixture->root . '/recipients';
            $postQuantum = file_get_contents($recipients);
            $check($fixture->invoke()['code'] === 0, 'Two post-quantum recipients were refused.');
            $first = $fixture->status()['last_success'];
            $accepted = $postQuantum . "age1tagpq1controlledhardwarerecipient\n";
            file_put_contents($recipients, $accepted);
            // The 'swap' capture replaces the recipients file with a classical recipient after the attempt has started.
            $check($fixture->invoke('swap')['code'] === 0, 'Hardware-held post-quantum recipient was refused.');
            $status = $fixture->status();
            $second = $status['last_success'];
            $object = file_get_contents($fixture->root . '/objects/' . basename($second['object_key']));
            $check(str_contains($object, "controlled-encryption-fixture\n" . $accepted . 'SQLite'), 'Encryption did not use the recipients the attempt checked.');
            $objects = glob($fixture->root . '/objects/*');
            $check(count($objects) === 2 && $first['object_key'] !== $second['object_key'], 'Backup overwrote history.');
            foreach ([$first, $second] as $success) {
                $check($success['capture_started_at'] <= $success['upload_completed_at'], 'Capture timestamp follows completion.');
                $check(hash_file('sha256', $fixture->root . '/objects/' . basename($success['object_key'])) === $success['sha256'], 'Published ciphertext hash is wrong.');
            }
            $calls = $fixture->calls();
            $check(in_array('--immutable', $calls[array_key_last($calls)][2], true), 'Upload was not immutable.');
            $check(!str_contains(json_encode([$calls, $status], JSON_THROW_ON_ERROR), 'private-password'), 'Backup disclosed credentials.');
            $fixture->assertClean();

            $refused = [
                'X25519' => $postQuantum . "age1controlledclassicalrecipient\n",
                'tagged P-256' => "age1tag1controlledhardwarerecipient\n",
                'plugin' => "age1yubikey1controlledpluginrecipient\n",
                'SSH' => "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIControlledRecipient\n",
                'unrecognised' => "AGE-SECRET-KEY-PQ-1CONTROLLEDIDENTITY\n",
                // age trims no whitespace but one trailing carriage return.
                'line 2: unrecognised' => "age1pq1controlledrecipient\n age1pq1secondcontrolledrecipient\n",
                'names no recipient' => "# recovery recipients\n\n",
                'is unreadable' => null,
            ];
            foreach ($refused as $reason => $content) {
                $content === null ? unlink($recipients) : file_put_contents($recipients, $content);
                $fixture->clearCalls();
                $result = $fixture->invoke();
                $check($result['code'] === 1 && $result['stdout'] === '' && $fixture->calls() === [], 'Refused recipients reached tools: ' . $reason);
                $status = $fixture->status();
                $check(
                    $status['latest_attempt']['outcome'] === 'failed' && str_contains($status['latest_attempt']['error'], $reason),
                    'Refusal did not record its reason: ' . $reason,
                );
                $check($status['last_success'] === $second && count(glob($fixture->root . '/objects/*')) === 2, 'Refused recipients wrote a backup: ' . $reason);
                $check(stripos(json_encode($status, JSON_THROW_ON_ERROR) . $result['stderr'], 'controlled') === false, 'Refusal disclosed a line of the recipients file: ' . $reason);
                $check($fixture->invoke(command: 'health')['code'] === 1, 'Refused recipients were healthy: ' . $reason);
                $fixture->assertClean();
            }
            file_put_contents($recipients, $postQuantum);

            foreach (['auth', 'redirect', 'content', 'stream', 'tls', 'incomplete', 'encrypt', 'prefix', 'headers', 'upload'] as $mode) {
                $fixture->clearCalls();
                $result = $fixture->invoke($mode);
                $check($result['code'] === 1 && $result['stdout'] === '', 'Failed backup CLI accepted ' . $mode);
                $status = $fixture->status();
                $check($status['latest_attempt']['outcome'] === 'failed' && $status['last_success'] === $second, 'Failure refreshed success: ' . $mode);
                if ($mode !== 'upload') {
                    $check(!in_array('rclone', array_column($fixture->calls(), 0), true), 'Failed capture uploaded: ' . $mode);
                }
                $check($fixture->invoke(command: 'health')['code'] === 1, 'Latest failure was healthy: ' . $mode);
                $fixture->assertClean();
            }

            $fixture->config['max_ciphertext_bytes'] = 20;
            $fixture->clearCalls();
            $check($fixture->invoke()['code'] === 1, 'Oversized ciphertext accepted.');
            $check(!in_array('rclone', array_column($fixture->calls(), 0), true), 'Oversized ciphertext uploaded.');
            $fixture->assertClean();
            $fixture->config['max_ciphertext_bytes'] = 4096;
            $fixture->config['attempt_timeout_seconds'] = 0.2;
            foreach (['hang', 'upload-hang'] as $mode) {
                $fixture->clearCalls();
                $start = hrtime(true);
                $check($fixture->invoke($mode)['code'] === 1, 'Deadline accepted ' . $mode);
                $check((hrtime(true) - $start) / 1e9 < 2, 'Deadline did not bound child lifetime: ' . $mode);
                $fixture->assertClean();
            }

            $fixture->config['attempt_timeout_seconds'] = 2;
            $fixture->clearCalls();
            $worker = new Process($fixture->arguments(), $fixture->root . '/shutdown.log', $fixture->environment('hang'));
            try {
                $deadline = microtime(true) + 3;
                while (count($fixture->calls()) < 2 && microtime(true) < $deadline) {
                    usleep(10000);
                }
                $check(count($fixture->calls()) >= 2, 'Capture children did not start.');
                $worker->signal(15);
                $exit = $worker->wait(3);
                $check($exit === 130, 'Shutdown did not report cancellation (' . $exit . '): ' . file_get_contents($fixture->root . '/shutdown.log'));
                $check($fixture->status()['latest_attempt']['outcome'] === 'failed', 'Shutdown did not publish failure.');
                $fixture->assertClean();
            } finally {
                $worker->close(false);
            }

            $fixture->config['attempt_timeout_seconds'] = 2;
            foreach ([[-301, 0], [-303, 1], [10, 1]] as [$offset, $expected]) {
                $captured = microtime(true) + $offset;
                $health = [
                    'last_success' => [
                        'capture_started_at' => self::timestamp($captured),
                        'upload_completed_at' => self::timestamp(microtime(true)),
                    ],
                ];
                file_put_contents($fixture->root . '/status.json', json_encode($health, JSON_THROW_ON_ERROR));
                $check($fixture->invoke(command: 'health')['code'] === $expected, 'Capture-age health bound was wrong for offset ' . $offset);
            }

            $valid = $fixture->config;
            $invalid = [
                ['rqlite_url', 'http://registry.baander.app'],
                ['rqlite_url', 'https://user:secret@registry.baander.app'],
                ['rqlite_url', 'https://registry.baander.app?secret'],
                ['rqlite_url', 'https://registry.baander.app#fragment'],
                ['attempt_timeout_seconds', 0],
                ['attempt_timeout_seconds', 300],
                ['attempt_timeout_seconds', true],
                ['max_ciphertext_bytes', 0],
                ['max_ciphertext_bytes', 1.5],
                ['max_ciphertext_bytes', true],
                ['destination', ':unnamed'],
                ['destination', 'missing-remote'],
                ['curl_config', ''],
            ];
            foreach ($invalid as [$key, $value]) {
                $fixture->config = [...$valid, $key => $value];
                $fixture->clearCalls();
                $result = $fixture->invoke();
                $check($result['code'] === 1 && $result['stdout'] === '' && $fixture->calls() === [], 'Invalid configuration reached tools: ' . $key);
                $check(!str_contains($result['stderr'], 'secret'), 'Invalid configuration exposed secrets.');
            }
            $fixture->config = $valid;
            foreach (["[backup]\ntype=s3\nendpoint=http://storage.baander.app\n", "[backup]\ntype=local\n"] as $remote) {
                file_put_contents($fixture->root . '/rclone.conf', $remote);
                $check($fixture->invoke()['code'] === 1, 'Insecure storage remote accepted.');
            }
            self::recipientLineEndings($python, $coordinator, $check);
            return $checks;
        } finally {
            $fixture->close();
        }
    }

    /**
     * A recipients file is read as age reads it: one trailing carriage return is dropped from a
     * line, and the last line needs no line feed. Age then receives the checked lines alone.
     * A fixture of its own keeps the history the main contract counts.
     *
     * @param \Closure(bool, string): void $check
     */
    private static function recipientLineEndings(string $python, string $coordinator, \Closure $check): void
    {
        $fixture = new BackupFixture($python, $coordinator);
        try {
            $checked = "controlled-encryption-fixture\nage1pq1controlledrecipient\nage1pq1secondcontrolledrecipient\nSQLite";
            foreach ([
                'CRLF line endings' => "age1pq1controlledrecipient\r\nage1pq1secondcontrolledrecipient\r\n",
                'no line feed after the last line' => "age1pq1controlledrecipient\nage1pq1secondcontrolledrecipient",
            ] as $shape => $content) {
                file_put_contents($fixture->root . '/recipients', $content);
                $check($fixture->invoke()['code'] === 0, 'Post-quantum recipients with ' . $shape . ' were refused.');
                $object = $fixture->root . '/objects/' . basename($fixture->status()['last_success']['object_key']);
                $check(str_contains((string) file_get_contents($object), $checked), 'Encryption did not get the checked lines of a file with ' . $shape . '.');
                $fixture->assertClean();
            }
        } finally {
            $fixture->close();
        }
    }

    private static function timestamp(float $time): string
    {
        return new \DateTimeImmutable('@' . sprintf('%.6F', $time))->format('Y-m-d\TH:i:s.uP');
    }
}

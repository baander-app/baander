<?php

declare(strict_types=1);

namespace Baander\RegistryTests;

use Swoole\Coroutine;
use Swoole\Coroutine\Channel;

final class LoadSmoke
{
    /**
     * @param list<float> $samples
     */
    public static function percentile(array $samples, int $percentage): float
    {
        Runtime::requireThat($samples !== [], 'Latency samples are empty.');
        sort($samples, SORT_NUMERIC);
        return $samples[max(0, (int) ceil(count($samples) * $percentage / 100) - 1)];
    }
    public static function processRssBytes(Process $process): int
    {
        $match = [];
        $status = file_get_contents('/proc/' . $process->pid() . '/status');
        Runtime::requireThat(
            $status !== false && preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $match) === 1,
            'Registry API RSS is unavailable.',
        );
        return (int) $match[1] * 1024;
    }
    /**
     * @param list<Api> $apis
     * @param list<array<string,mixed>> $registrations
     * @return array<string,int|float>
     */
    public static function runPhase(array $apis, array $registrations, int $seconds, float $lookupRate, float $heartbeatRate): array
    {
        $schedule = [];
        foreach (['lookup' => $lookupRate, 'heartbeat' => $heartbeatRate] as $kind => $rate) {
            for ($index = 0; $index / $rate < $seconds; ++$index) {
                $schedule[] = [$index / $rate, $kind, $index];
            }
        }
        usort($schedule, static fn(array $left, array $right): int => $left <=> $right);
        $latencies = ['lookup' => [], 'heartbeat' => []];
        $pending = $maximumPending = 0;
        $maximumLag = 0.0;
        $failures = [];
        $slots = new Channel(24);
        for ($index = 0; $index < 24; ++$index) {
            $slots->push(true);
        }
        $start = Runtime::now();
        foreach ($schedule as [$due, $kind, $index]) {
            $remaining = $start + $due - Runtime::now();
            if ($remaining > 0) {
                Coroutine::sleep(max(0.001, $remaining));
            }
            self::checkCancellation();
            if ($failures !== []) {
                break;
            }
            $maximumLag = max($maximumLag, Runtime::now() - $start - $due);
            // After a pause of its own, which may last a second, the generator sends everything
            // that fell due in it at once. Those requests are not the registry's backlog.
            Runtime::requireThat(
                $pending < 64 + $maximumLag * ($lookupRate + $heartbeatRate),
                sprintf('Registry workload generated an unbounded request backlog: %d requests, with the generator at most %.3fs late.', $pending, $maximumLag),
            );
            ++$pending;
            $maximumPending = max($maximumPending, $pending);
            Coroutine::create(static function () use ($apis, $registrations, $kind, $index, $slots, &$pending, &$latencies, &$failures): void {
                $slots->pop();
                try {
                    $api = $apis[$index % count($apis)];
                    $item = $registrations[$index % count($registrations)];
                    $started = Runtime::now();
                    [$status, $body] = $kind === 'lookup' ? $api->request('GET', '/api/servers/' . $item['publicId']) : $api->request('POST', '/api/servers/register', $item, false);
                    $latency = Runtime::now() - $started;
                    $reason = json_encode($body['error'] ?? null, JSON_THROW_ON_ERROR);
                    Runtime::requireThat(
                        $status === 200 && ($body['data']['publicId'] ?? null) === $item['publicId'],
                        sprintf(
                            '%s failed for %s after %.3fs, with %d requests open: HTTP %d, %s',
                            $kind,
                            $item['publicId'],
                            $latency,
                            $pending,
                            $status,
                            $reason,
                        ),
                    );
                    $latencies[$kind][] = $latency;
                } catch (\Throwable $failure) {
                    $failures[] = $failure;
                } finally {
                    --$pending;
                    $slots->push(true);
                }
            });
        }
        $deadline = Runtime::now() + 10;
        while ($pending > 0 && Runtime::now() < $deadline) {
            self::checkCancellation();
            Coroutine::sleep(0.005);
        }
        Runtime::requireThat($pending === 0, 'Registry workload did not drain within ten seconds.');
        if ($failures !== []) {
            throw $failures[0];
        }
        Runtime::requireThat($maximumLag <= 1, sprintf('Load generator fell %.3fs behind schedule.', $maximumLag));
        return [
            'lookups' => count($latencies['lookup']),
            'heartbeats' => count($latencies['heartbeat']),
            'lookup_p95_ms' => round(self::percentile($latencies['lookup'], 95) * 1000, 2),
            'lookup_p99_ms' => round(self::percentile($latencies['lookup'], 99) * 1000, 2),
            'heartbeat_p95_ms' => round(self::percentile($latencies['heartbeat'], 95) * 1000, 2),
            'heartbeat_p99_ms' => round(self::percentile($latencies['heartbeat'], 99) * 1000, 2),
            'maximum_pending' => $maximumPending,
            'maximum_dispatch_lag_ms' => round($maximumLag * 1000, 2),
        ];
    }
    /**
     * Holds `$connections` requests open, each after it sent `$bytes` of one chunk-size line
     * that never ends, and returns the API's peak RSS over the following second, while the
     * API drains what the kernel still buffers. A bounded read buffer closes each request
     * early, which ends its write.
     */
    public static function pushUnterminatedChunkLines(Api $api, int $connections, int $bytes): int
    {
        $written = new Channel($connections);
        $release = new Channel($connections);
        $failures = [];
        for ($index = 0; $index < $connections; ++$index) {
            Coroutine::create(static function () use ($api, $bytes, $written, $release, &$failures): void {
                $stream = null;
                try {
                    $stream = Http::connect('api.registry.baander.app', '127.0.0.1', $api->port, $api->cluster->apiTls, 6);
                    $wire = "POST /api/servers/register HTTP/1.1\r\nHost: api.registry.baander.app\r\n"
                        . "Transfer-Encoding: chunked\r\n\r\n1;";
                    $piece = str_repeat('a', 65536);
                    for ($sent = 0; $sent < $bytes; $sent += strlen($piece)) {
                        if (!@fwrite($stream, $wire . $piece)) {
                            break;
                        }
                        $wire = '';
                    }
                } catch (\Throwable $failure) {
                    $failures[] = $failure;
                } finally {
                    $written->push(true);
                    $release->pop(30);
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            });
        }
        try {
            for ($index = 0; $index < $connections; ++$index) {
                Runtime::requireThat($written->pop(30) !== false, 'Unterminated chunk-line writer did not finish.');
            }
            if ($failures !== []) {
                throw $failures[0];
            }
            $peak = 0;
            $until = Runtime::now() + 1;
            do {
                $peak = max($peak, self::processRssBytes($api->process));
                Coroutine::sleep(0.05);
            } while (Runtime::now() < $until);
            return $peak;
        } finally {
            for ($index = 0; $index < $connections; ++$index) {
                $release->push(true);
            }
        }
    }
    private static function checkCancellation(): void
    {
        if (Coroutine::isCanceled()) {
            throw new \RuntimeException('Registry workload was cancelled.');
        }
    }

    public static function run(string $rqlited, string $server, int $normalSeconds = 10, int $burstSeconds = 10): void
    {
        Runtime::requireThat(
            $normalSeconds >= 2 && $normalSeconds <= 300 && $burstSeconds >= 2 && $burstSeconds <= 300,
            'Workload phase duration must be between 2 and 300 seconds.',
        );
        $directory = Runtime::temporaryDirectory('baander-registry-load-');
        $cluster = null;
        $apis = [];
        try {
            $cluster = new Cluster($directory, $rqlited, 3);
            $cluster->start();
            for ($index = 0; $index < 3; ++$index) {
                $apis[] = new Api(
                    $cluster,
                    $server,
                    "load-api-{$index}",
                    array_map(static fn(int $node): array => [$node, $cluster->httpPorts[$node]], [0, 1, 2]),
                    8,
                );
            }
            $registrations = [];
            for ($index = 0; $index < 100; ++$index) {
                $registration = ClusterContract::registration(sprintf('load-%03d', $index));
                [$status, $body] = $apis[$index % count($apis)]->request('POST', '/api/servers/register', $registration);
                Runtime::requireThat($status === 200 && ($body['data']['revision'] ?? null) === 1, 'Initial registration failed.');
                $registrations[] = $registration;
            }
            foreach (array_slice($registrations, 0, 10) as $registration) {
                Runtime::requireThat($apis[0]->request('GET', '/api/servers/' . $registration['publicId'])[0] === 200, 'Registry warm-up lookup failed.');
            }
            $report = [];
            $peak = 0;
            // Allow both ten-second drains, two seconds for the sampler, both permitted
            // one-second dispatch lags, ten seconds for the held unterminated requests and one
            // second of overhead.
            Runtime::runCoroutines(static function () use ($apis, $registrations, $normalSeconds, $burstSeconds, &$report, &$peak): void {
                $sampling = new \stdClass();
                $sampling->active = true;
                $samplingFailures = [];
                $stopped = new Channel(1);
                Coroutine::create(static function () use ($apis, &$sampling, &$samplingFailures, &$peak, $stopped): void {
                    try {
                        while ($sampling->active && !Coroutine::isCanceled()) {
                            foreach ($apis as $api) {
                                $peak = max($peak, self::processRssBytes($api->process));
                            }
                            Coroutine::sleep(0.05);
                        }
                    } catch (\Throwable $failure) {
                        $samplingFailures[] = $failure;
                    } finally {
                        $stopped->push(true);
                    }
                });
                try {
                    $normal = self::runPhase($apis, $registrations, $normalSeconds, 20, 100 / 60);
                    $burst = self::runPhase($apis, $registrations, $burstSeconds, 100, 500 / 60);
                    $held = self::pushUnterminatedChunkLines($apis[0], 32, 4 * 1024 * 1024);
                    $peak = max($peak, $held);
                    Runtime::requireThat(
                        $apis[0]->request('GET', '/health')[0] === 200,
                        'Unterminated chunk lines broke liveness.',
                    );
                } finally {
                    $sampling->active = false;
                    Runtime::requireThat($stopped->pop(2) !== false, 'Registry API memory sampler did not stop.');
                }
                Runtime::requireThat($samplingFailures === [], 'Registry API memory sampling failed.');
                $report = [
                    'normal' => $normal,
                    'burst' => $burst,
                    'unterminated_chunk_lines_rss_mib' => round($held / 1024 / 1024, 2),
                    'api_peak_rss_mib' => round($peak / 1024 / 1024, 2),
                ];
            }, $normalSeconds + $burstSeconds + 35);
            echo json_encode($report, JSON_THROW_ON_ERROR) . "\n";
            foreach (['lookup_p95_ms', 'heartbeat_p95_ms'] as $key) {
                Runtime::requireThat($report['normal'][$key] <= 1000, 'Normal latency exceeded release threshold.');
            }
            foreach (['lookup_p99_ms', 'heartbeat_p99_ms'] as $key) {
                Runtime::requireThat(
                    $report['normal'][$key] <= 2000 && $report['burst'][$key] <= 3000,
                    'Tail latency exceeded release threshold.',
                );
            }
            Runtime::requireThat($peak <= 64 * 1024 * 1024, 'Registry API exceeded 64 MiB peak sampled RSS.');
            echo "PASS: bounded three-voter registry workload smoke.\n";
        } finally {
            try {
                Runtime::closeResources([...$apis, $cluster]);
            } finally {
                Runtime::removeTree($directory);
            }
        }
    }
}

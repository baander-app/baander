<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Web;

use Baander\Containers\Docker\Client as DockerClient;
use Baander\Containers\Resources\ResourceLedger;
use Baander\Containers\Resources\ResourceKind;
use Baander\DevQualification\Fixtures\FixtureSecrets;
use Baander\DevQualification\Fixtures\Runtime;
use Baander\DevQualification\Fixtures\CheckoutArchive;
use Baander\Process\Execution\ProcessResult;
use Throwable;

/**
 * Runs the delivery server against disposable PostgreSQL, Redis and mail resources.
 */
final class RuntimeWorkflow
{
    private const int MONITOR_INTERVAL_SECONDS = 2;

    public const int CONNECT_BOUND_SECONDS = 10;

    /**
     * Connects to the stopped PostgreSQL's address that can hold worker 0 one after another.
     * Docker's DNS still returns a stopped container's address for about a second, and nothing
     * answers there. Worker 0's PostgreSQL I/O does not yield, so it starts no other connect
     * while one waits, and once that one ends the name is gone and later connects fail at the
     * lookup.
     */
    private const int STALE_ADDRESS_CONNECTS = 1;

    /** Docker's DNS keeping the stopped name, the checks' own run time and the log polls. */
    private const int REPORT_MARGIN_SECONDS = 4;

    /**
     * How long after PostgreSQL's stop the monitor has to report it. One of the two monitor
     * intervals is the tick after a held connect ends; in the other, a repeated report shows.
     */
    public const int POSTGRES_REPORT_WAIT_SECONDS = self::STALE_ADDRESS_CONNECTS * self::CONNECT_BOUND_SECONDS
        + 2 * self::MONITOR_INTERVAL_SECONDS
        + self::REPORT_MARGIN_SECONDS;

    /** Long enough after the stop to see a report that held connects in series delayed. */
    private const int SILENCE_WATCH_SECONDS = 40;

    private const int POSTGRES_PORT = 5432;

    private const array PROC_NET_TCP_STATES = [
        1 => 'ESTABLISHED', 2 => 'SYN_SENT', 3 => 'SYN_RECV', 4 => 'FIN_WAIT1', 5 => 'FIN_WAIT2', 6 => 'TIME_WAIT',
        7 => 'CLOSE', 8 => 'CLOSE_WAIT', 9 => 'LAST_ACK', 10 => 'LISTEN', 11 => 'CLOSING',
    ];

    /** getent ahosts resolves through getaddrinfo, as libpq does. */
    private const string HOST_LOOKUP_SCRIPT = <<<'SH'
        start=$(date +%s%N)
        answer=$(timeout 12 getent ahosts postgres)
        status=$?
        echo "getent ahosts postgres exited $status after $(( ($(date +%s%N) - start) / 1000000 )) ms: $(echo "$answer" | head -n 1)"
        SH;

    /** Run as root: reading another process's system call needs ptrace access. */
    private const string WORKER_STATE_SCRIPT = <<<'SH'
        for pid; do
            echo "pid $pid"
            echo "stat $(cat /proc/$pid/stat)"
            echo "wchan $(cat /proc/$pid/wchan)"
            echo "syscall $(cat /proc/$pid/syscall)"
            for fd in /proc/$pid/fd/*; do readlink "$fd"; done | sed -n 's/^socket:\[\([0-9]*\)\]$/socket \1/p'
        done 2>/dev/null
        echo tcp
        cat /proc/net/tcp
        echo udp
        cat /proc/net/udp
        echo arp
        cat /proc/net/arp
        SH;

    public readonly Runtime $runtime;
    public readonly DockerClient $docker;
    public readonly string $id;
    public readonly string $appDirectory;
    private readonly string $serveLog;
    private readonly ResourceLedger $resources;
    private ?string $archive = null;
    private ?string $archiveDirectory = null;
    private ?string $capacityOrigin = null;
    private ?string $capacityProxyIp = null;
    public readonly string $artifacts;
    public function __construct(private readonly string $root, private readonly bool $security = false, private readonly bool $capacity = false)
    {
        $this->runtime = new Runtime($root, budget: $capacity ? 'liveCapacity' : ($security ? 'webSecurity' : 'webRuntime'));
        $this->docker = $this->runtime->docker();
        $this->id = ($security ? 'baander-security-' : 'baander-web-') . time() . '-' . bin2hex(random_bytes(4));
        $this->appDirectory = ($this->runtime->environment['BAANDER_TEST_CHECKOUT_IN_IMAGE'] ?? '0') === '1'
            ? $this->runtime->layout()->root
            : '/tmp/baander-' . ($security ? 'security' : 'web') . '-runtime';
        $this->artifacts = Runtime::artifacts($root, $this->id);
        $this->resources = $this->runtime->resources($this->artifacts);
        $this->serveLog = '/tmp/' . ($security ? 'security' : 'web') . '-runtime-serve.log';
    }

    public static function main(string $root): int
    {
        $workflow = new self($root);
        return $workflow->execute($workflow->scenarios(...));
    }

    /**
     * @param callable(self):void $scenarios
     */
    public function execute(callable $scenarios): int
    {
        $failed = true;
        try {
            $this->prepare();
            $scenarios($this);
            $failed = false;
            return 0;
        } finally {
            $this->runtime->cleaning = true;
            if ($failed) {
                try {
                    if ($this->runtime->docker()->run(['inspect', $this->id . '-app'], timeout: $this->runtime->configuration->budgets->seconds('process'), check: false)->exitCode === 0) {
                        fwrite(STDERR, "--- app:serve output (last 100 lines)\n");
                        $log = $this->runtime->docker()->run(['exec', $this->id . '-app', 'tail', '-n', '100', $this->serveLog], timeout: $this->runtime->configuration->budgets->seconds('process'), check: false);
                        fwrite(STDERR, $log->stdout . $log->stderr);
                    }
                } catch (Throwable $diagnostic) {
                    fwrite(STDERR, $diagnostic->getMessage() . "\n");
                }
            }
            $report = $this->resources->cleanup(max(0.0, ($this->runtime->cleanupExecutor()->context->deadline ?? 0.0) - Runtime::now()));
            if (!$report->successful()) {
                fwrite(STDERR, $report->message() . "\n");
            }
            if ($this->archive !== null && is_file($this->archive)) {
                unlink($this->archive);
            }
            if ($this->archiveDirectory !== null && is_dir($this->archiveDirectory)) {
                rmdir($this->archiveDirectory);
            }
            $this->runtime->close();
            if (!$failed && !$report->successful()) {
                throw new \RuntimeException($report->message());
            }
        }
    }

    /** @param list<string> $arguments */
    public function docker(array $arguments, ?string $input = null, bool $check = true): ProcessResult
    {
        return $this->docker->run(
            $arguments,
            input: $input,
            timeout: $this->runtime->configuration->budgets->seconds('process'),
            check: $check,
        );
    }

    /**
     * @param non-empty-list<string> $arguments
     */
    public function app(array $arguments, ?string $input = null, bool $check = true): ProcessResult
    {
        return $this->docker(
            ['exec', '-i', ...$this->originEnvironment(), '-w', $this->appDirectory, $this->id . '-app', ...$arguments],
            input: $input,
            check: $check,
        );
    }

    public function capacityOrigin(): string
    {
        return $this->capacityOrigin ?? throw new \LogicException('Capacity ingress has not been allocated.');
    }

    /** @return list<string> */
    private function originEnvironment(): array
    {
        return $this->capacityOrigin === null ? [] : [
            '-e', 'APP_URL=' . $this->capacityOrigin,
            '-e', 'DEFAULT_URI=' . $this->capacityOrigin,
            '-e', 'APP_DOMAIN=' . $this->capacityOrigin,
            '-e', 'TRUSTED_PROXIES=' . $this->capacityProxyIp,
        ];
    }

    /**
     * @param non-empty-list<string> $arguments
     */
    public function fixture(array $arguments): void
    {
        $result = $this->app($arguments);
        fwrite(STDOUT, $result->stdout);
        fwrite(STDERR, $result->stderr);
    }

    public function redisReady(): bool
    {
        $result = $this->docker(['exec', '-e', 'REDISCLI_AUTH=6706af0164f758b3cf2c9fe7d5446dbb', $this->id . '-redis', 'redis-cli', 'ping'], check: false);
        return $result->exitCode === 0 && trim($result->stdout) === 'PONG';
    }

    private function postgresReady(bool $check = false): bool
    {
        return $this->docker(
            ['exec', $this->id . '-postgres', 'pg_isready', '-h', '127.0.0.1', '-U', 'baander', '-d', 'web_test'],
            check: $check,
        )->exitCode === 0;
    }

    /**
     * Polls the same bounded attempt count as the container qualification scripts.
     */
    public function attempts(callable $condition, int $count, float $interval = 1): void
    {
        for ($attempt = 0; $attempt < $count; ++$attempt) {
            if ($condition()) {
                return;
            }
            $this->runtime->pause($interval);
        }
    }

    private function prepare(): void
    {
        $this->resources->create(ResourceKind::Network, $this->id, ['--internal']);
        if ($this->capacity) {
            $this->resources->create(ResourceKind::Network, $this->id . '-ingress', []);
        }
        $this->container($this->id . '-redis', [
            '--network',
            $this->id,
            '--network-alias',
            'redis',
            '-e',
            'REDIS_ARGS=--requirepass 6706af0164f758b3cf2c9fe7d5446dbb',
            $this->runtime->image('fixtureRedis')->id,
        ]);
        $this->container($this->id . '-postgres', [
            '--network',
            $this->id,
            '--network-alias',
            'postgres',
            '-e',
            'POSTGRES_USER=baander',
            '-e',
            'POSTGRES_PASSWORD=013fea06e80783d46de8a1782c1e6d0a',
            '-e',
            'POSTGRES_DB=web_test',
            $this->runtime->image('postgres')->id,
        ]);
        if (!$this->security) {
            $this->container($this->id . '-mailpit', [
                '--network',
                $this->id,
                '--network-alias',
                'mailpit',
                $this->runtime->image('mailpit')->id,
            ]);
        }
        $this->attempts(fn(): bool => $this->postgresReady() && $this->redisReady() && $this->mailReady(), 30);
        $this->postgresReady(check: true);
        Runtime::require($this->redisReady(), 'Redis did not answer PONG.');
        $this->mailReady(check: true);
        $this->startApp();
        if ($this->capacity) {
            $this->startCapacityIngress();
        }
        $this->stageCheckout();
        $this->app(['mkdir', '-p', 'storage/media', 'storage/conversions', ...$this->security ? ['var/log'] : []]);
        $this->app([
            'sh',
            '-c',
            'test -f config/secrets/oauth/access-token.secret || (umask 077 && mkdir -p config/secrets/oauth && '
                . 'openssl rand -hex 32 > config/secrets/oauth/access-token.secret)',
        ]);
        $this->app(['php', 'bin/console', 'doctrine:migrations:migrate', '--no-interaction']);
        if (!$this->security) {
            $this->provisionUsers();
        }
        $this->docker([
            'exec',
            '-d',
            ...$this->originEnvironment(),
            '-w',
            $this->appDirectory,
            $this->id . '-app',
            'sh',
            '-c',
            'exec php bin/console app:serve --no-interaction > ' . $this->serveLog . ' 2>&1',
        ]);
        $this->attempts(
            fn(): bool => $this->app(['curl', '-fsS', '-o', '/dev/null', 'http://127.0.0.1:9501/live'], check: false)->exitCode === 0,
            60,
        );
        $this->app(['curl', '-fsS', '-o', '/dev/null', 'http://127.0.0.1:9501/live']);
    }

    private function mailReady(bool $check = false): bool
    {
        return $this->security || $this->docker(['exec', $this->id . '-mailpit', '/mailpit', 'readyz'], check: $check)->exitCode === 0;
    }

    /** @param list<string> $arguments */
    private function container(string $name, array $arguments): void
    {
        $this->resources->create(ResourceKind::Container, $name, $arguments);
        $this->docker(['start', $name]);
    }

    private function startApp(): void
    {
        $environment = [
            'APP_ENV=prod',
            'APP_DEBUG=0',
            'XDEBUG_MODE=off',
            'OTEL_ENABLED=false',
            'BAANDER_LOG_LEVEL=info',
            ...FixtureSecrets::assignments(),
            'APP_URL=https://baander.app',
            'DEFAULT_URI=https://baander.app',
            'APP_DOMAIN=http://127.0.0.1:9501',
            'AUTH_EXTRA_ORIGINS=http://127.0.0.1:9501',
            'HEALTH_MONITOR_INTERVAL_SECONDS=' . self::MONITOR_INTERVAL_SECONDS,
            'MAILER_DSN=smtp://mailpit:1025',
            'MAIL_FROM_ADDRESS=noreply@baander.app',
            'MEDIA_STORAGE_PATH=' . $this->appDirectory . '/storage/media',
            'CONVERT_STORAGE_PATH=' . $this->appDirectory . '/storage/conversions',
            'REDIS_PASSWORD=6706af0164f758b3cf2c9fe7d5446dbb',
            'REDIS_URL=redis://default:6706af0164f758b3cf2c9fe7d5446dbb@redis:6379',
            'MESSENGER_TRANSPORT_DSN=redis://default:6706af0164f758b3cf2c9fe7d5446dbb@redis:6379/messages',
            'DATABASE_URL=postgresql://baander:013fea06e80783d46de8a1782c1e6d0a@postgres:5432/web_test?serverVersion=18&charset=utf8',
            'DATABASE_CONTROL_URL=postgresql://baander:013fea06e80783d46de8a1782c1e6d0a@postgres:5432/web_test?serverVersion=18&charset=utf8',
        ];
        $arguments = [
            '--privileged',
            '--network',
            $this->id,
            '--entrypoint',
            'sleep',
        ];
        if ($this->capacity) {
            array_push($arguments, '--network-alias', 'app');
        }
        foreach ($environment as $variable) {
            array_push($arguments, '-e', $variable);
        }
        $this->container($this->id . '-app', [
            ...$arguments,
            $this->runtime->image('application')->id,
            'infinity',
        ]);
    }

    private function startCapacityIngress(): void
    {
        $this->docker->assertLocalPublishedPorts();
        $name = $this->id . '-ingress';
        $this->resources->create(ResourceKind::Container, $name, [
            '--network', $this->id,
            '--publish', '127.0.0.1::9443',
            '--entrypoint', 'sleep',
            $this->runtime->image('application')->id, 'infinity',
        ]);
        $this->docker(['network', 'connect', $name, $name]);
        $this->docker(['start', $name]);
        $inspection = json_decode($this->docker(['inspect', $name])->stdout, true, flags: JSON_THROW_ON_ERROR)[0];
        $bindings = $inspection['NetworkSettings']['Ports']['9443/tcp'] ?? [];
        Runtime::require(count($bindings) === 1 && $bindings[0]['HostIp'] === '127.0.0.1', 'Capacity ingress must publish only on loopback.');
        $port = $bindings[0]['HostPort'] ?? '';
        Runtime::require(is_string($port) && ctype_digit($port) && (int) $port > 0 && (int) $port <= 65535, 'Docker returned no capacity ingress port.');
        $proxyIp = $inspection['NetworkSettings']['Networks'][$this->id]['IPAddress'] ?? null;
        Runtime::require(is_string($proxyIp) && filter_var($proxyIp, FILTER_VALIDATE_IP) !== false, 'Docker returned no internal capacity proxy address.');
        $this->capacityProxyIp = $proxyIp;
        $this->capacityOrigin = 'https://127.0.0.1:' . $port;
    }

    private function stageCheckout(): void
    {
        if (($this->runtime->environment['BAANDER_TEST_CHECKOUT_IN_IMAGE'] ?? '0') === '1') {
            return;
        }
        $this->docker(['exec', $this->id . '-app', 'mkdir', '-p', $this->appDirectory]);
        $directory = sys_get_temp_dir() . '/baander-web-checkout-' . (random_bytes(8) |> bin2hex(...));
        Runtime::require(mkdir($directory, 0700), 'Cannot reserve private checkout directory.');
        $this->archiveDirectory = $directory;
        $this->archive = $directory . '/checkout.tar';
        $paths = [
            'vendor',
            'scripts/vendor',
            'scripts/bootstrap.php',
            'src',
            'tests',
            'config',
            'packages',
            'migrations',
            'bin',
            'docker/general',
            'templates',
            'public',
            ...$this->security ? [] : ['scripts/web-runtime'],
            'phpunit.xml.dist',
            '.env.example',
            '.env.test',
            'composer.json',
            'composer.lock',
            'translations',
        ];
        CheckoutArchive::create(
            $this->runtime,
            $this->archive,
            $paths,
            $this->security ? ['config/secrets/oauth', 'config/secrets/*.decrypt.private.php'] : [],
        );
        Runtime::require(chmod($this->archive, 0644), 'Cannot make copied checkout readable in the app container.');
        $destination = '/tmp/baander-runtime-checkout.tar';
        $this->docker(['cp', $this->archive, $this->id . '-app:' . $destination]);
        $this->app(['tar', '-xf', $destination]);
    }

    private function provisionUsers(): void
    {
        foreach ([
            ['web-runtime-dansk@baander.app', 'Web Runtime Dansk', [], "Web-runtime-test-only-1\n"],
            [
                'web-runtime-admin@baander.app',
                'Web Runtime Admin',
                ['--role', 'admin', '--force'],
                "Web-runtime-test-only-2\n",
            ],
            [
                'web-runtime-super-admin@baander.app',
                'Web Runtime Super Admin',
                ['--role', 'super-admin', '--force'],
                "Web-runtime-test-only-3\n",
            ],
        ] as [$email, $name, $options, $password]) {
            $this->app(
                [
                    'php',
                    'bin/console',
                    'app:user:create',
                    '--no-interaction',
                    '--password',
                    ...$options,
                    $email,
                    $name,
                ],
                $password,
            );
            if ($email === 'web-runtime-dansk@baander.app') {
                $this->app(['php', 'bin/console', 'app:user:setting', 'set', $email, 'language', 'da', '--no-interaction']);
            }
        }
        $this->app(['php', 'bin/console', 'app:settings:set', 'transcode.enabled', 'true', '--no-interaction']);
        $this->app(['php', 'bin/console', 'app:auth:setup-clients', '--no-interaction']);
        $this->fixture(['php', 'tests/Fixtures/web-runtime.php', 'prepare', 'web-runtime-admin@baander.app']);
    }

    private function scenarios(): void
    {
        echo "app:serve answers /live in the production environment.\n";
        $status = json_decode(
            $this->app(['curl', '-fsS', 'http://127.0.0.1:9200/api/server'])->stdout,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        Runtime::require(
            ($status['server']['settings']['task_worker_num'] ?? 0) === 0,
            'Delivery server unexpectedly has task workers.',
        );
        $this->fixture(['php', 'tests/Fixtures/web-runtime.php', 'mail']);
        $this->fixture(['php', 'tests/Fixtures/web-runtime.php', 'stream']);
        $this->fixture(['php', 'tests/Fixtures/web-runtime.php', 'original']);
        $this->fixture(['php', 'tests/Fixtures/web-runtime.php', 'transfers']);
        $answers = $this->app(['php', 'tests/Fixtures/web-runtime.php', 'safari'])->stdout;
        $baseline = $this->root . '/tests/Fixtures/WebRuntime/safari-in-progress.txt';
        $actual = rtrim($answers, "\n") . "\n";
        if (file_get_contents($baseline) !== $actual) {
            $this->runtime->run(['diff', '-u', $baseline, '-'], input: $actual, check: false, interactive: false)
            |> static function (ProcessResult $difference): void {
                fwrite(STDERR, $difference->stdout . $difference->stderr);
            };
            throw new \RuntimeException('The answers to the Safari request sequence differ from the baseline (diff above).');
        }
        echo "The answers to the Safari request sequence match the baseline.\n";
        $this->postgresOutage();
        $this->redisOutage();
    }

    /**
     * @return list<string>
     */
    private function workers(): array
    {
        $master = trim($this->app(['pgrep', '-o', '-f', '^php bin/console app:serve'], check: false)->stdout);
        if ($master === '') {
            return [];
        }
        $manager = trim($this->app(['pgrep', '-P', $master, '-f', '^php bin/console app:serve'], check: false)->stdout);
        if ($manager === '') {
            return [];
        }
        $workers = trim($this->app(['pgrep', '-P', $manager], check: false)->stdout)
            |> (static fn(string $text): array => $text === '' ? [] : explode("\n", $text));
        sort($workers, SORT_STRING);
        return $workers;
    }

    /**
     * @return list<string>
     */
    private function degradations(string $component): array
    {
        return $this->app(['grep', '-F', 'Health degradation detected', 'var/log/prod.log'], check: false)->stdout
            |> (static fn(string $text): array => explode("\n", $text))
            |> (static fn(array $lines): array => array_filter($lines, static fn(string $line): bool => str_contains($line, '"component":"' . $component . '"')))
            |> array_values(...);
    }

    /**
     * @param (\Closure(): string)|null $diagnostics
     */
    private function requireOneDegradation(string $component, string $name, int $attempts, ?\Closure $diagnostics = null): string
    {
        $lines = [];
        $this->attempts(
            function () use ($component, &$lines): bool {
                $lines = $this->degradations($component);
                return $lines !== [];
            },
            $attempts,
        );
        if ($lines === []) {
            throw new \RuntimeException(
                "The health monitor did not report {$name} unhealthy while it was stopped." . ($diagnostics === null ? '' : "\n" . $diagnostics()),
            );
        }
        Runtime::require(
            count($lines) === 1,
            "The health monitor reported {$name} unhealthy " . count($lines) . " times during one outage:\n" . implode("\n", $lines),
        );
        return $lines[0];
    }

    private static function loggedAfterStop(float $stopping, string $line): string
    {
        $datetime = json_decode($line, true)['datetime'] ?? null;
        $after = is_string($datetime)
            ? sprintf('%.1f s', (float) new \DateTimeImmutable($datetime)->format('U.u') - $stopping)
            : 'an unknown time';
        return "The monitor logged PostgreSQL unhealthy {$after} after the stop began.";
    }

    private function containerAddress(string $container): string
    {
        return trim($this->docker(['inspect', '--format', '{{(index .NetworkSettings.Networks "' . $this->id . '").IPAddress}}', $container])->stdout);
    }

    /**
     * @param list<string> $workers
     */
    private function blockedWorkers(float $stopping, string $address, array $workers): string
    {
        sort($workers, SORT_NUMERIC);
        $report = ["PostgreSQL had the address {$address}. Web workers by PID, worker 0 first: " . implode(' ', $workers) . '.'];
        $elapsed = static fn(): string => sprintf('+%.1f s', microtime(true) - $stopping);
        $seen = [];
        $lookup = null;
        do {
            $at = $elapsed();
            ['states' => $states, 'arp' => $arp] = $this->workerStates($workers);
            foreach ($states as $pid => $state) {
                if (($seen[$pid] ?? null) !== $state) {
                    $report[] = "{$at} worker {$pid}: {$state}";
                    $seen[$pid] = $state;
                }
            }
            if ($lookup === null) {
                $at = $elapsed();
                $lookup = trim($this->docker(['exec', $this->id . '-app', 'sh', '-c', self::HOST_LOOKUP_SCRIPT], check: false)->stdout);
                $report[] = "{$at} {$lookup}";
            }
            $reported = $this->degradations('postgresql')[0] ?? null;
            $watching = $reported === null && microtime(true) - $stopping < self::SILENCE_WATCH_SECONDS;
            if ($watching) {
                $this->runtime->pause(self::MONITOR_INTERVAL_SECONDS);
            }
        } while ($watching);
        $report[] = $reported === null
            ? 'The monitor had not reported PostgreSQL ' . self::SILENCE_WATCH_SECONDS . ' s after the stop began.'
            : self::loggedAfterStop($stopping, $reported);
        $report[] = "ARP table:\n" . $arp;
        return implode("\n", $report);
    }

    /**
     * @param list<string> $workers
     * @return array{states: array<string, string>, arp: string}
     */
    private function workerStates(array $workers): array
    {
        $sections = ['workers' => [], 'tcp' => [], 'udp' => [], 'arp' => []];
        $section = 'workers';
        $output = $this->docker(['exec', '-u', 'root', $this->id . '-app', 'sh', '-c', self::WORKER_STATE_SCRIPT, 'sh', ...$workers], check: false)->stdout;
        foreach (explode("\n", rtrim($output, "\n")) as $line) {
            if (array_key_exists($line, $sections)) {
                $section = $line;
            } else {
                $sections[$section][] = $line;
            }
        }
        $sockets = self::postgresTcpSockets($sections['tcp']) + self::udpSockets($sections['udp']);
        $details = [];
        $pid = '';
        foreach ($sections['workers'] as $line) {
            [$key, $value] = explode(' ', $line, 2) + [1 => ''];
            if ($key === 'pid') {
                $pid = $value;
            } elseif ($key !== 'socket') {
                $details[$pid][$key] = $value;
            } elseif (isset($sockets[$value])) {
                $details[$pid]['sockets'][] = $sockets[$value];
            }
        }
        $states = [];
        foreach ($workers as $worker) {
            $detail = $details[$worker] ?? [];
            $stat = $detail['stat'] ?? '';
            $states[$worker] = $stat === '' ? 'gone' : implode('; ', [
                'state ' . substr($stat, strrpos($stat, ')') + 2, 1),
                'wchan ' . ($detail['wchan'] ?? ''),
                'syscall ' . (explode(' ', $detail['syscall'] ?? '') |> (static fn(array $fields): array => array_slice($fields, 0, 4)) |> (static fn(array $fields): string => implode(' ', $fields))),
                ...$detail['sockets'] ?? [],
            ]);
        }
        return ['states' => $states, 'arp' => implode("\n", array_slice($sections['arp'], 1))];
    }

    /**
     * @param list<string> $table
     * @return array<string, string> by inode
     */
    private static function postgresTcpSockets(array $table): array
    {
        $sockets = [];
        foreach (self::procNetRows($table) as $inode => $row) {
            if ($row['port'] === self::POSTGRES_PORT) {
                $sockets[$inode] = sprintf(
                    'TCP to %s:%d %s, %d retransmits',
                    $row['address'],
                    $row['port'],
                    self::PROC_NET_TCP_STATES[$row['state']] ?? $row['state'],
                    $row['retransmits'],
                );
            }
        }
        return $sockets;
    }

    /**
     * @param list<string> $table
     * @return array<string, string> by inode
     */
    private static function udpSockets(array $table): array
    {
        return array_map(static fn(array $row): string => "UDP to {$row['address']}:{$row['port']}", self::procNetRows($table));
    }

    /**
     * @param list<string> $table
     * @return array<string, array{address: string, port: int, state: int, retransmits: int}> by inode
     */
    private static function procNetRows(array $table): array
    {
        $rows = [];
        foreach (array_slice($table, 1) as $row) {
            $fields = preg_split('/\s+/', trim($row));
            if ($fields === false || count($fields) < 10) {
                continue;
            }
            [$address, $port] = explode(':', $fields[2]);
            $rows[$fields[9]] = [
                // The address is in host byte order, little-endian on x86 and arm64.
                'address' => str_split($address, 2) |> array_reverse(...) |> (static fn(array $bytes): string => implode('.', array_map(hexdec(...), $bytes))),
                'port' => (int) hexdec($port),
                'state' => (int) hexdec($fields[3]),
                'retransmits' => (int) hexdec($fields[6]),
            ];
        }
        return $rows;
    }

    private function postgresOutage(): void
    {
        $address = $this->containerAddress($this->id . '-postgres');
        $stopped = time();
        $stopping = microtime(true);
        $this->docker(['stop', $this->id . '-postgres']);
        $this->runtime->pause(2 * self::MONITOR_INTERVAL_SECONDS);
        $line = $this->requireOneDegradation(
            'postgresql',
            'PostgreSQL',
            self::POSTGRES_REPORT_WAIT_SECONDS - 2 * self::MONITOR_INTERVAL_SECONDS,
            fn(): string => $this->blockedWorkers($stopping, $address, $this->workers()),
        );
        echo self::loggedAfterStop($stopping, $line) . "\n";
        $old = $this->workers();
        Runtime::require($old !== [], 'The delivery server has no HTTP workers.');
        $reloaded = time();
        $this->app(['curl', '-fsS', '-o', '/dev/null', '-X', 'PATCH', 'http://127.0.0.1:9200/api/server']);
        $new = [];
        $this->attempts(
            function () use ($old, &$new): bool {
                $new = $this->workers();
                return count($new) === count($old) && array_intersect($old, $new) === [];
            },
            40,
            0.5,
        );
        Runtime::require(
            count($new) === count($old) && array_intersect($old, $new) === [],
            'The server did not replace its workers after the reload (before: ' . implode(' ', $old) . '; after: ' . implode(' ', $new) . ').',
        );
        echo "PostgreSQL stopped; the monitor saw it and the server reloaded its workers during the outage.\n";
        $started = time();
        $this->docker(['start', $this->id . '-postgres']);
        $this->attempts($this->postgresReady(...), 30);
        $this->postgresReady(check: true);
        $arguments = [
            'php',
            'tests/Fixtures/web-runtime.php',
            'alert',
            (string) $stopped,
            (string) $reloaded,
            (string) $started,
        ];
        $result = $this->app([...$arguments, 'wait']);
        echo $result->stdout;
        $this->runtime->pause(6);
        $this->app($arguments);
        echo "No second alert arrived in the next 6 seconds.\n";
    }

    private function redisAlerts(): string
    {
        return rtrim(
            $this->docker([
                'exec',
                '-e',
                'PGPASSWORD=013fea06e80783d46de8a1782c1e6d0a',
                $this->id . '-postgres',
                'psql',
                '-h',
                '127.0.0.1',
                '-U',
                'baander',
                '-d',
                'web_test',
                '-tA',
                '-c',
                "SELECT u.email FROM notifications n JOIN users u ON u.id = n.user_id\n"
                    . " WHERE n.event_type = 'admin.health_degraded' AND n.reference_data->>'component' = 'redis'\n ORDER BY u.email",
            ])->stdout,
            "\n",
        );
    }

    private function redisOutage(): void
    {
        $fixture = ['php', 'scripts/web-runtime/redis-outage.php'];
        $admins = "web-runtime-admin@baander.app\nweb-runtime-super-admin@baander.app";
        $this->fixture([...$fixture, 'login']);
        $this->docker(['stop', $this->id . '-redis']);
        $result = $this->app([...$fixture, 'outage']);
        echo $result->stdout;
        $this->requireOneDegradation('redis', 'Redis', 10);
        echo "Redis stopped; the monitor saw it.\n";
        $this->docker(['start', $this->id . '-redis']);
        $this->attempts($this->redisReady(...), 30);
        Runtime::require($this->redisReady(), 'Redis did not recover.');
        $result = $this->app([...$fixture, 'recovered']);
        echo $result->stdout;
        $this->attempts(fn(): bool => $this->redisAlerts() === $admins, 20);
        Runtime::require(
            $this->redisAlerts() === $admins,
            'Expected one Redis alert for each of ' . str_replace("\n", ' ', $admins) . ', got: ' . $this->redisAlerts(),
        );
        $this->runtime->pause(6);
        Runtime::require($this->redisAlerts() === $admins, 'A second Redis alert arrived: ' . $this->redisAlerts());
        echo "Each administrator has one Redis alert, and no second alert arrived in the next 6 seconds.\n";
    }
}

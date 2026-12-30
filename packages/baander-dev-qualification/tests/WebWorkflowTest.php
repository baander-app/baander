<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevQualification\Fixtures\Web\ShutdownAssertions;
use Baander\Process\Execution\ProcessRunner;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WebWorkflowTest extends TestCase
{
    /** The variables that choose the Docker endpoint, context, client or captured target the tooling runs against. */
    private const array DOCKER_TARGET_VARIABLES = ['DOCKER_HOST', 'DOCKER_CONTEXT', 'BAANDER_TEST_DOCKER_CONTEXT', 'BAANDER_DOCKER_EXECUTABLE', 'BAANDER_TOOLING_TARGET_FILE'];

    private const string PROBE = <<<'LOG'
probe 100.000000 before_shutdown signal=15
probe 100.100000 ping fd=5
probe 100.200000 ping fd=5
probe 100.300000 worker_shutdown_call result=true
client 100.400000 hold_response status=200 body=drained errno=0
client 100.500000 ws_close_frame code=1012 reason=restart
client 100.600000 keepalive_during_drain status=200 body=pong errno=0
probe 104.000000 master_hold_end
client 104.100000 idle_eof bytes=0 errno=0
probe 104.200000 worker_stop id=0 master_wchan=do_wait master_threads=1 connections=0
probe 104.300000 shutdown
LOG;

    public function testProbeRequiresExternallyObservedShutdownOrder(): void
    {
        ShutdownAssertions::probe(self::PROBE);
        self::assertStringContainsString('+4.100000', ShutdownAssertions::timeline(self::PROBE, 100));
    }

    /** @return iterable<string,array{string}> */
    public static function brokenProbes(): iterable
    {
        yield 'repeated before shutdown' => [self::PROBE . "\nprobe 100.010000 before_shutdown signal=15"];
        yield 'timer ended before held response' => [str_replace('client 100.400000 hold_response', 'client 104.400000 hold_response', self::PROBE)];
        yield 'WebSocket frame wrong code' => [str_replace('code=1012', 'code=1000', self::PROBE)];
        yield 'keepalive went to new fd' => [str_replace('probe 100.200000 ping fd=5', 'probe 100.200000 ping fd=6', self::PROBE)];
        yield 'connection closed during timer' => [str_replace('client 104.100000 idle_eof', 'client 103.100000 idle_eof', self::PROBE)];
        yield 'worker stopped while reactor threads alive' => [str_replace('master_threads=1', 'master_threads=2', self::PROBE)];
        yield 'worker has connection left' => [str_replace('connections=0', 'connections=1', self::PROBE)];
        yield 'missing shutdown callback' => [str_replace('probe 104.300000 shutdown', 'probe 104.300000 other', self::PROBE)];
    }

    #[DataProvider('brokenProbes')]
    public function testProbeNegativeControlsFail(string $text): void
    {
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::probe($text);
    }

    public function testShutdownRequiresOneDrainAndCorrectWorkerWindow(): void
    {
        $log = "Web server drain started: deadline 10 s, window 3 s, worker stop wait 1 s.\n"
            . "Swoole HTTP Server has been successfully shutdown\n"
            . "Drain window closed after 0.4 s, every worker drained; reset 0 client connection(s).\n";
        ShutdownAssertions::drainCount($log, 0);
        self::assertSame(.4, ShutdownAssertions::drainedWindow($log, true));
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::drainCount($log . $log, 0);
    }

    public function testMissingWorkerDrainCannotPassItsWindow(): void
    {
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::drainedWindow('Drain window closed after 3.0 s, the window passed; reset 1 client connection(s).', true);
    }

    public function testTheDrainStartsWhenTheLastServerSaysSoHoweverLateItsSignalCame(): void
    {
        $log = "2026-12-30T02:39:01.000000000Z Web server drain started: deadline 10 s, window 3 s, worker stop wait 1 s.\n"
            . "2026-12-30T02:39:04.500000000Z Swoole HTTP Server started on http://0.0.0.0:9501\n"
            . "2026-12-30T02:39:13.850250125Z Web server drain started: deadline 10 s, window 3 s, worker stop wait 1 s.\n"
            . "2026-12-30T02:39:16.550000000Z Drain window closed after 2.7 s, every worker drained; reset 0 client connection(s).\n";
        self::assertEqualsWithDelta(1_798_598_353.85025, ShutdownAssertions::drainStartedAt($log), 0.00001);
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::drainStartedAt("2026-12-30T02:39:04.500000000Z Swoole HTTP Server started on http://0.0.0.0:9501\n");
    }

    public function testKeepaliveResponsesMustChangeBeforeEof(): void
    {
        $ready = "client 100.0 ready status=200 connection=keep-alive\nclient 101.0 ready status=503 connection=close\n";
        $live = "client 100.0 live status=200 connection=keep-alive draining=false\nclient 101.0 live status=200 connection=close draining=true\n";
        ShutdownAssertions::keepalive($ready, false);
        ShutdownAssertions::keepalive($live, true);
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::keepalive($ready . "client 100.5 ready_eof errno=0\n", false);
    }

    public function testServiceRestartCloseFramePrecedesConnectionEnd(): void
    {
        ShutdownAssertions::websocket("client 100.0 ws_close_frame code=1012 reason=service restart\nclient 100.1 ws_closed\n");
        ShutdownAssertions::websocket("client 100.0 ws_close_frame code=1012 reason=service restart\n");
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::websocket("client 99.0 ws_closed\nclient 100.0 ws_close_frame code=1012 reason=service restart\n");
    }

    public function testDeliveryOnlyRejectsExecutorsButIgnoresZombies(): void
    {
        $server = '{"server":{"settings":{"task_worker_num":0}}}';
        ShutdownAssertions::deliveryOnly($server, "Z ffmpeg --old\nS php bin/console app:serve\n");
        $this->expectException(RuntimeException::class);
        ShutdownAssertions::deliveryOnly($server, 'S /usr/bin/ffmpeg -i track');
    }

    public function testMemoryReadsTheLargestWorkerFromServerStatsAgainstTheLimit(): void
    {
        $stats = json_encode([
            'workers' => [
                ['worker_id' => 0, 'memory' => ['usage' => 30.1, 'peak' => 40.0, 'real' => 36.0, 'real_peak' => 44.0]],
                ['worker_id' => 1, 'memory' => ['usage' => 38.2, 'peak' => 41.0, 'real' => 42.5, 'real_peak' => 46.0]],
            ],
            'missing_workers' => [],
            'worker_errors' => [],
            'redis' => ['connected' => true],
        ], JSON_THROW_ON_ERROR);

        self::assertSame(['peak' => 42.5, 'limit' => 128.0], ShutdownAssertions::memory($stats, '128M'));
        self::assertSame(['peak' => 42.5, 'limit' => 1024.0], ShutdownAssertions::memory($stats, "1G\n"));
        self::assertNull(ShutdownAssertions::memory($stats, '-1'), 'No limit, no share of it.');
        self::assertNull(ShutdownAssertions::memory('{"workers":[],"missing_workers":[0],"worker_errors":[]}', '128M'));
        self::assertNull(ShutdownAssertions::memory('Server control socket unavailable', '128M'));
    }

    public function testFailedContainerStartCleansOnlyOwnedResourcesAndRetainsFailureStatus(): void
    {
        $directory = sys_get_temp_dir() . '/web-shutdown-test-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        symlink(dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/web-shutdown-docker.php', $directory . '/docker');
        $trace = $directory . '/trace';
        $runner = new ProcessRunner();
        try {
            $result = $runner->run(new ProcessSpec(
                argv: [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/test.php', 'run', 'web-shutdown'],
                environment: self::childEnvironment([
                    'PATH' => $directory . ':' . getenv('PATH'),
                    'WEB_WORKFLOW_TRACE' => $trace,
                    'BAANDER_TEST_ARTIFACTS' => $directory . '/artifacts',
                ]),
                timeout: 60,
                processGroup: true,
            ));
            self::assertSame(42, $result->exitCode, $result->stdout . $result->stderr);
            self::assertStringContainsString('injected client start failure', $result->stderr);
            $commands = file($trace, FILE_IGNORE_NEW_LINES)
                |> (static fn(array $lines): array => array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
            $application = array_values(array_filter($commands, static fn(array $command): bool => ($command[2] ?? '') === 'create' && in_array('APP_DOMAIN=http://127.0.0.1:9501', $command, true)));
            self::assertCount(1, $application);
            $urlArguments = array_filter($application[0], static fn(string $argument): bool => preg_match('/^(APP_URL|DEFAULT_URI|APP_DOMAIN|AUTH_EXTRA_ORIGINS)=/', $argument) === 1);
            self::assertSame(
                ['APP_URL=https://baander.app', 'DEFAULT_URI=https://baander.app', 'APP_DOMAIN=http://127.0.0.1:9501', 'AUTH_EXTRA_ORIGINS=http://127.0.0.1:9501'],
                array_values($urlArguments),
            );
            $network = array_values(array_filter($commands, static fn(array $command): bool => in_array('--internal', $command, true)))[0];
            $id = $network[array_key_last($network)];
            $removals = array_values(array_filter($commands, static fn(array $command): bool => ($command[2] ?? '') === 'rm'));
            self::assertSame(
                array_map(static fn(string $suffix): string => hash('sha256', $id . '-' . $suffix), ['client', 'postgres', 'redis']),
                array_column($removals, 6),
            );
            foreach ($removals as $removal) {
                self::assertSame(['--host', 'unix:///web-fixture.sock', 'rm', '--force', '--volumes', '--'], array_slice($removal, 0, 6));
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $removal[6]);
            }
            self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 2, 2) === ['network', 'rm']));
        } finally {
            self::removeDirectory($directory);
        }
    }

    public function testCancellationStopsPendingCommandAndStillRemovesOwnedContainers(): void
    {
        $directory = sys_get_temp_dir() . '/web-shutdown-interrupt-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        symlink(dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/web-shutdown-docker.php', $directory . '/docker');
        $trace = $directory . '/trace';
        $ready = $directory . '/ready';
        $runner = new ProcessRunner();
        $process = $runner->start(new ProcessSpec(
            argv: [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/test.php', 'run', 'web-shutdown'],
            environment: self::childEnvironment([
                'PATH' => $directory . ':' . getenv('PATH'),
                'WEB_WORKFLOW_TRACE' => $trace,
                'BAANDER_TEST_ARTIFACTS' => $directory . '/artifacts',
                'WEB_WORKFLOW_HANG' => '1',
                'WEB_WORKFLOW_READY' => $ready,
            ]),
            timeout: 60,
            processGroup: true,
            terminationGrace: 30,
        ));
        try {
            $until = hrtime(true) / 1e9 + 20;
            do {
                clearstatcache(true, $ready);
                if (is_file($ready)) {
                    break;
                }
                usleep(10000);
            } while (hrtime(true) / 1e9 < $until);
            self::assertFileExists($ready);
            $process->cancel(15);
            $result = $runner->wait($process);
            self::assertSame(143, $result->exitCode, $result->stderr);
            $commands = file($trace, FILE_IGNORE_NEW_LINES)
                |> (static fn(array $lines): array => array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
            self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 2, 2) === ['rm', '--force']));
            self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 2, 2) === ['network', 'rm']));
        } finally {
            if ($process->result() === null) {
                $process->cancel(9);
                $runner->wait($process);
            }
            self::removeDirectory($directory);
        }
    }

    /**
     * The caller's environment without its Docker target, so the child resolves the fake `docker` first on PATH
     * and that fake's context whatever the calling shell sets.
     *
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private static function childEnvironment(array $overrides): array
    {
        $environment = array_diff_key(getenv(), array_flip(self::DOCKER_TARGET_VARIABLES));

        return array_replace($environment, $overrides);
    }

    private static function removeDirectory(string $directory): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }

    /** @return iterable<string,array{bool}> */
    public static function checkoutModes(): iterable
    {
        yield 'current checkout' => [false];
        yield 'baked checkout' => [true];
    }

    #[DataProvider('checkoutModes')]
    public function testCheckoutSelectionKeepsRequiredFixturesAndDoesNotRunStoppedProbeCommands(bool $baked): void
    {
        $directory = sys_get_temp_dir() . '/web-shutdown-stage-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        symlink(dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/web-shutdown-docker.php', $directory . '/docker');
        symlink(dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/web-shutdown-tar.php', $directory . '/tar');
        $trace = $directory . '/docker-trace';
        $tarTrace = $directory . '/tar-trace';
        $runner = new ProcessRunner();
        try {
            $result = $runner->run(new ProcessSpec(
                argv: [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/test.php', 'run', 'web-shutdown'],
                environment: self::childEnvironment([
                    'PATH' => $directory . ':' . getenv('PATH'),
                    'WEB_WORKFLOW_TRACE' => $trace,
                    'BAANDER_TEST_ARTIFACTS' => $directory . '/artifacts',
                    'WEB_WORKFLOW_TAR_TRACE' => $tarTrace,
                    'WEB_WORKFLOW_STAGE' => '1',
                    'BAANDER_TEST_CHECKOUT_IN_IMAGE' => $baked ? '1' : '0',
                ]),
                timeout: 60,
                processGroup: true,
            ));
            self::assertSame(43, $result->exitCode, $result->stdout . $result->stderr);
            $archives = file($tarTrace, FILE_IGNORE_NEW_LINES)
                |> (static fn(array $lines): array => array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
            self::assertCount($baked ? 1 : 2, $archives);
            self::assertSame(['tests/Fixtures/WebShutdown'], array_slice($archives[array_key_last($archives)], 2));
            if (!$baked) {
                self::assertSame(
                    [
                        'vendor',
                        'scripts/vendor',
                        'scripts/bootstrap.php',
                        'src',
                        'tests/Fixtures/WebShutdown',
                        'tests/Fixtures/WebRuntime',
                        'tests/Fixtures/Auth',
                        'tests/Fixtures/web-runtime.php',
                        'config',
                        'packages',
                        'migrations',
                        'bin',
                        'docker/general',
                        'templates',
                        'public',
                        '.env.example',
                        'composer.json',
                        'composer.lock',
                        'translations',
                    ],
                    array_slice($archives[0], 2, -3),
                );
            }
            $commands = file($trace, FILE_IGNORE_NEW_LINES)
                |> (static fn(array $lines): array => array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
            foreach ($commands as $command) {
                if (($command[2] ?? '') === 'exec') {
                    self::assertFalse(array_any($command, static fn(string $argument): bool => str_ends_with($argument, '-probe')));
                }
            }
        } finally {
            self::removeDirectory($directory);
        }
    }
}

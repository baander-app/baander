<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use Baander\DevQualification\Fixtures\Web\RuntimeWorkflow;
use Baander\Process\Execution\ProcessRunner;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\TestCase;

final class WebRuntimeWorkflowTest extends TestCase
{
    private string $directory;
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-web-workflow-' . (random_bytes(6) |> bin2hex(...));
        mkdir($this->directory, 0700);
        $source = str_replace(
            "dirname(__DIR__, 4) . '/vendor/autoload.php'",
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            file_get_contents(dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/WebRuntimeCommand.php'),
        );
        foreach (['docker', 'tar'] as $binary) {
            file_put_contents($this->directory . '/' . $binary, $source);
            chmod($this->directory . '/' . $binary, 0700);
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * @return array{int,string,list<array{binary:string,arguments:list<string>,input:string}>}
     */
    private function runWorkflow(string $name, string $mode = 'success', bool $baked = false): array
    {
        $environment = getenv();
        $environment['PATH'] = $this->directory . ':' . $environment['PATH'];
        $environment['BAANDER_TEST_ARTIFACTS'] = $this->directory . '/artifacts';
        $environment['WEB_RUNTIME_CALLS'] = $this->directory . '/calls';
        $environment['WEB_RUNTIME_MODE'] = $mode;
        $environment['WEB_RUNTIME_ROOT'] = dirname(__DIR__, 3);
        $environment['BAANDER_TEST_CHECKOUT_IN_IMAGE'] = $baked ? '1' : '0';
        unset($environment['DOCKER_HOST'], $environment['DOCKER_CONTEXT'], $environment['BAANDER_TEST_DOCKER_ENDPOINT']);
        $result = new ProcessRunner()->run(new ProcessSpec(
            $name === 'capacity'
                ? ['php', $this->directory . '/capacity.php', dirname(__DIR__, 3)]
                : [PHP_BINARY, dirname(__DIR__, 3) . '/scripts/test.php', 'run', $name . '-runtime'],
            cwd: dirname(__DIR__, 3),
            environment: $environment,
            timeout: 80,
        ));
        $calls = file($this->directory . '/calls', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
            |> (static fn(array $lines): array => array_map(static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines));
        return [$result->exitCode, $result->stdout . $result->stderr, $calls];
    }

    /**
     * @param list<array{binary:string,arguments:list<string>,input:string}> $calls
     * @return list<list<string>>
     */
    private static function dockerCalls(array $calls): array
    {
        return $calls
            |> (static fn(array $calls): array => array_filter(
                $calls,
                static fn(array $call): bool => $call['binary'] === 'docker' && $call['arguments'] !== ['context', 'show'],
            ))
            |> (static fn(array $calls): array => array_map(static fn(array $call): array => array_slice($call['arguments'], 2), $calls))
            |> array_values(...);
    }

    public function testSecurityRunsEveryOutagePhaseAndExcludesCheckoutSecrets(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('security');
        self::assertSame(0, $status, $output);
        $commands = self::dockerCalls($calls);
        $phases = [];
        foreach ($commands as $command) {
            $index = array_search('tests/Fixtures/websocket-runtime.php', $command, true);
            if ($index !== false) {
                $phases[] = $command[$index + 1];
            }
        }
        self::assertSame(
            ['normal', 'prepare-outage', 'outage', 'recovered', 'prepare-outage', 'outage', 'recovered', 'logs'],
            $phases,
        );
        // The request-identity drill verifies proofs against Redis, so it runs once, before the first outage.
        $identity = array_filter($commands, static fn(array $command): bool => in_array('tests/Fixtures/request-identity-runtime.php', $command, true)) |> array_keys(...);
        self::assertCount(1, $identity);
        self::assertLessThan(array_find_key($commands, static fn(array $command): bool => $command[0] === 'pause'), $identity[0]);
        $tar = (array_filter($calls, static fn(array $call): bool => $call['binary'] === 'tar') |> array_values(...))[0]['arguments'];
        self::assertContains('--exclude=config/secrets/oauth', $tar);
        self::assertContains('--exclude=config/secrets/*.decrypt.private.php', $tar);
        self::assertContains('packages', $tar);
        self::assertTrue(array_any($commands, static fn(array $command): bool => $command[0] === 'rm'));
        self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 0, 3) === ['stop', '-t', '1']));
        self::assertTrue(array_any($commands, static fn(array $command): bool => $command[0] === 'pause'));
        self::assertTrue(array_any($commands, static fn(array $command): bool => $command[0] === 'unpause'));
    }

    public function testBakedImageSkipsArchiveAndStillRunsSecurityChecks(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('security', baked: true);
        self::assertSame(0, $status, $output);
        self::assertFalse(array_any($calls, static fn(array $call): bool => $call['binary'] === 'tar'));
        self::assertFalse(array_any(self::dockerCalls($calls), static fn(array $call): bool => $call[0] === 'cp'));
        self::assertTrue(array_any(self::dockerCalls($calls), static fn(array $call): bool => in_array('/opt/baander', $call, true)));
    }

    public function testCommandFailureRetainsExitAndDiagnosticsDespiteCleanupFailure(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('security', 'fixture-failure');
        self::assertSame(29, $status, $output);
        self::assertStringContainsString('security-characterization-failure', $output);
        self::assertStringContainsString('owned-serve-diagnostic', $output);
        $commands = self::dockerCalls($calls);
        self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 0, 2) === ['network', 'rm']));
    }

    public function testCanaryFailsAndCleansOwnedResources(): void
    {
        [$status, $output] = $this->runWorkflow('security', 'canary');
        self::assertSame(1, $status);
        self::assertStringContainsString('A malformed request credential reached runtime logs.', $output);
    }

    public function testCleanupFailureChangesSuccessfulExit(): void
    {
        [$status, $output] = $this->runWorkflow('security', 'cleanup-failure', baked: true);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString('Retry receipt:', $output);
        $receipt = $this->directory . '/artifacts/resources.json';
        self::assertFileExists($receipt);
        $ownership = json_decode(file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(4, $ownership['resources']);
        self::assertSame('unix:///web-fixture.sock', $ownership['target']['endpoint']);
    }

    public function testEarlyFailureStillAttemptsOwnedCleanupAndPreservesStatus(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('web', 'early-failure');
        self::assertSame(37, $status, $output);
        $commands = self::dockerCalls($calls);
        self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 0, 2) === ['network', 'inspect']));
        self::assertFalse(array_any($commands, static fn(array $command): bool => $command[0] === 'rm'));
    }

    public function testSafariMismatchPrintsDiffAndStopsBeforeOutage(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('web', 'safari-mismatch');
        self::assertSame(1, $status, $output);
        self::assertStringContainsString('wrong-baseline', $output);
        self::assertStringContainsString('differ from the baseline', $output);
        $tar = (array_filter($calls, static fn(array $call): bool => $call['binary'] === 'tar') |> array_values(...))[0]['arguments'];
        self::assertContains('scripts/web-runtime', $tar);
        self::assertFalse(array_any($tar, static fn(string $argument): bool => str_starts_with($argument, '--exclude=')));
        self::assertFalse(array_any(self::dockerCalls($calls), static fn(array $call): bool => $call[0] === 'stop'));
        $passwords = array_filter(
            array_column($calls, 'input'),
            static fn(string $input): bool => str_starts_with($input, 'Web-runtime-test-only-'),
        ) |> array_values(...);
        self::assertSame(["Web-runtime-test-only-1\n", "Web-runtime-test-only-2\n", "Web-runtime-test-only-3\n"], $passwords);
    }

    public function testAMissedPostgresqlReportFailsWithWhatTheWorkersWaitedIn(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('web', 'postgres-late', baked: true);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString('The health monitor did not report PostgreSQL unhealthy while it was stopped.', $output);
        self::assertStringContainsString('PostgreSQL had the address 172.19.0.3. Web workers by PID, worker 0 first: 31 32.', $output);
        self::assertMatchesRegularExpression(
            '/\+\d+\.\d s worker 31: state S; wchan do_sys_poll; syscall 7 0x7ffc8a1b2c40 0x1 0x7530; '
                . 'TCP to 172\.19\.0\.3:5432 SYN_SENT, 3 retransmits; UDP to 127\.0\.0\.11:53\n/',
            $output,
        );
        self::assertMatchesRegularExpression('/worker 32: state S; wchan do_epoll_wait; syscall 232 0x5 0x7ffc8a1b0000 0x400\n/', $output);
        self::assertMatchesRegularExpression('/\+\d+\.\d s getent ahosts postgres exited 2 after 4 ms/', $output);
        self::assertMatchesRegularExpression('/The monitor logged PostgreSQL unhealthy \d+\.\d s after the stop began\./', $output);
        self::assertStringContainsString("ARP table:\n172.19.0.3       0x1         0x2         02:42:ac:13:00:03", $output);
        $commands = self::dockerCalls($calls);
        self::assertTrue(array_any($commands, static fn(array $command): bool => array_slice($command, 0, 3) === ['exec', '-u', 'root'] && array_slice($command, -2) === ['31', '32']));
        self::assertFalse(array_any($commands, static fn(array $call): bool => in_array('PATCH', $call, true)));
    }

    public function testARepeatedPostgresqlReportFailsWithItsLines(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('web', 'postgres-twice', baked: true);
        self::assertSame(1, $status, $output);
        self::assertStringContainsString('The health monitor reported PostgreSQL unhealthy 2 times during one outage:', $output);
        self::assertStringNotContainsString('PostgreSQL had the address', $output);
        self::assertFalse(array_any(self::dockerCalls($calls), static fn(array $call): bool => in_array('PATCH', $call, true)));
    }

    public function testWebRunsReloadAndBothOutageAlertChecks(): void
    {
        [$status, $output, $calls] = $this->runWorkflow('web', baked: true);
        self::assertSame(0, $status, $output);
        self::assertMatchesRegularExpression('/The monitor logged PostgreSQL unhealthy \d+\.\d s after the stop began\./', $output);
        self::assertStringContainsString('Each administrator has one Redis alert', $output);
        $commands = self::dockerCalls($calls);
        $application = array_filter($commands, static fn(array $command): bool => $command[0] === 'create' && in_array('APP_DOMAIN=http://127.0.0.1:9501', $command, true)) |> array_values(...);
        self::assertCount(1, $application);
        self::assertSame(
            ['APP_URL=https://baander.app', 'DEFAULT_URI=https://baander.app', 'APP_DOMAIN=http://127.0.0.1:9501', 'AUTH_EXTRA_ORIGINS=http://127.0.0.1:9501'],
            array_filter($application[0], static fn(string $argument): bool => preg_match('/^(APP_URL|DEFAULT_URI|APP_DOMAIN|AUTH_EXTRA_ORIGINS)=/', $argument) === 1) |> array_values(...),
        );
        $preparations = array_filter($commands, static fn(array $command): bool => in_array('tests/Fixtures/web-runtime.php', $command, true) && in_array('prepare', $command, true)) |> array_values(...);
        self::assertCount(1, $preparations);
        self::assertSame(['php', 'tests/Fixtures/web-runtime.php', 'prepare', 'web-runtime-admin@baander.app'], array_slice($preparations[0], -4));
        self::assertCount(1, array_filter($commands, static fn(array $command): bool => array_last($command) === 'original'));
        self::assertCount(1, array_filter($commands, static fn(array $command): bool => array_last($command) === 'transfers'));
        $alerts = array_filter($commands, static fn(array $command): bool => in_array('alert', $command, true)) |> array_values(...);
        self::assertCount(2, $alerts);
        self::assertSame('wait', array_last($alerts[0]));
        self::assertNotSame('wait', array_last($alerts[1]));
        self::assertTrue(array_any($commands, static fn(array $call): bool => in_array('PATCH', $call, true)));
        $phases = [];
        foreach ($commands as $command) {
            $index = array_search('scripts/web-runtime/redis-outage.php', $command, true);
            if ($index !== false) {
                $phases[] = $command[$index + 1];
            }
        }
        self::assertSame(['login', 'outage', 'recovered'], $phases);
    }

    public function testThePostgresqlReportWaitCoversOneBoundedConnectTwoMonitorIntervalsAndAMargin(): void
    {
        self::assertSame(BaanderDriverMiddleware::TCP_USER_TIMEOUT_MILLISECONDS, RuntimeWorkflow::CONNECT_BOUND_SECONDS * 1000);
        self::assertSame(1 * 10 + 2 * 2 + 4, RuntimeWorkflow::POSTGRES_REPORT_WAIT_SECONDS);
    }

    public function testCapacityPublishesOnlyAnOwnedIngressWhileApplicationAndDependenciesStayInternal(): void
    {
        $source = file_get_contents($this->directory . '/docker');
        $handler = <<<'PHP'
if ($arguments[0] === 'network' && ($arguments[1] ?? '') === 'connect') {
    file_put_contents(getenv('WEB_RUNTIME_CALLS') . '.front-attached', 'yes');
    exit(0);
}
if ($arguments[0] === 'inspect') {
    $name = end($arguments);
    $instance = str_ends_with($name, '-ingress') ? substr($name, 0, -8) : substr($name, 0, -4);
    $published = is_file(getenv('WEB_RUNTIME_CALLS') . '.front-attached');
    echo json_encode([[
        'NetworkSettings' => [
            'Ports' => ['9443/tcp' => $published ? [['HostIp' => '127.0.0.1', 'HostPort' => '32796']] : null],
            'Networks' => [$instance => ['IPAddress' => '172.31.0.3']],
        ],
        'HostConfig' => ['PortBindings' => ['9443/tcp' => [['HostIp' => '127.0.0.1', 'HostPort' => '']]]],
    ]]);
    exit(0);
}
PHP;
        $boundary = 'WebDockerState::handle($arguments, getenv(\'WEB_RUNTIME_CALLS\'));';
        file_put_contents($this->directory . '/docker', str_replace($boundary, $handler . "\n" . $boundary, $source));
        file_put_contents($this->directory . '/capacity.php', <<<'PHP'
<?php
require $_SERVER['argv'][1] . '/vendor/autoload.php';
try {
    exit((new Baander\DevQualification\Fixtures\Web\RuntimeWorkflow($_SERVER['argv'][1], capacity: true))->execute(
        static function (Baander\DevQualification\Fixtures\Web\RuntimeWorkflow $web): void {
            echo 'Capacity prepared: ', $web->capacityOrigin(), "\n";
        },
    ));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage());
    exit(1);
}
PHP);
        [$status, $output, $calls] = $this->runWorkflow('capacity', 'capacity', baked: true);
        self::assertSame(0, $status, $output);
        self::assertStringContainsString('Capacity prepared: https://127.0.0.1:32796', $output);
        $commands = self::dockerCalls($calls);
        $networks = array_filter($commands, static fn(array $command): bool => array_slice($command, 0, 2) === ['network', 'create']) |> array_values(...);
        self::assertCount(2, $networks);
        self::assertContains('--internal', $networks[0]);
        self::assertNotContains('--internal', $networks[1]);
        $internal = array_last($networks[0]);
        $connections = array_filter($commands, static fn(array $command): bool => array_slice($command, 0, 2) === ['network', 'connect']) |> array_values(...);
        self::assertCount(1, $connections);
        self::assertStringEndsWith('-ingress', $connections[0][3]);
        self::assertSame(array_last($networks[1]), $connections[0][2]);
        foreach ($commands as $command) {
            if ($command[0] !== 'create') {
                continue;
            }
            $name = $command[array_search('--name', $command, true) + 1];
            self::assertSame($internal, $command[array_search('--network', $command, true) + 1]);
            if (str_ends_with($name, '-ingress')) {
                self::assertContains('127.0.0.1::9443', $command);
            } else {
                self::assertNotContains('--publish', $command);
            }
        }
        self::assertTrue(array_any($commands, static fn(array $command): bool => $command[0] === 'exec' && in_array('TRUSTED_PROXIES=172.31.0.3', $command, true)));
        self::assertLessThan(array_search(['start', $connections[0][3]], $commands, true), array_search($connections[0], $commands, true));
        self::assertFileDoesNotExist($this->directory . '/artifacts/resources.json');
    }
}

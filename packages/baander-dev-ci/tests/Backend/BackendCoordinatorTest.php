<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Backend;

use Baander\Configuration\ToolingConfiguration;
use Baander\DevCi\Backend\Coordinator;
use Baander\DevCi\Backend\HostTurn;
use Baander\DevCi\Backend\Runtime;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BackendCoordinatorTest extends TestCase
{
    private const string RUN_ID = '0123456789abcdef0123456789abcdef';

    private string $directory;
    private EngineExecutor $executor;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-backend-tooling-' . bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        $this->executor = new EngineExecutor(ExecutionContext::bounded(120, getenv()));
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        Collector::remove($this->directory);
    }

    /** @param array<string,string>|null $environment */
    private function runtime(?array $environment = null): Runtime
    {
        return new Runtime($this->directory, 60, dirname(__DIR__, 4), $environment);
    }

    public function testDiscoveryPartitionsNativeOrdinaryAndRoundRobinServiceFilesExactlyOnce(): void
    {
        $files = [
            'tests/Unit/OrdinaryTest.php',
            'tests/Unit/NativeTest.php',
            'packages/baander-phpstan-rules/tests/RuleTest.php',
        ];
        for ($index = 0; $index < 7; ++$index) {
            $files[] = 'tests/Integration/Case' . $index . 'Test.php';
        }
        $lanes = Coordinator::partition($files, ['tests/Unit/NativeTest.php' => 'native reactor'], 3);
        self::assertSame(['tests/Unit/NativeTest.php'], $lanes['native']['files']);
        self::assertSame(
            [
                'files' => ['packages/baander-phpstan-rules/tests/RuleTest.php', 'tests/Unit/OrdinaryTest.php'],
                'processes' => 2,
                'batch' => 25,
                'services' => false,
                'privileged' => false,
            ],
            $lanes['ordinary'],
        );
        self::assertSame(
            [
                'tests/Integration/Case0Test.php',
                'tests/Integration/Case3Test.php',
                'tests/Integration/Case6Test.php',
            ],
            $lanes['stack-1']['files'],
        );
        $assigned = array_merge(...array_column($lanes, 'files'));
        sort($files);
        sort($assigned);
        self::assertSame($files, $assigned);
        foreach (['native', 'stack-1', 'stack-2', 'stack-3'] as $lane) {
            self::assertSame(1, $lanes[$lane]['processes']);
            self::assertSame(1, $lanes[$lane]['batch']);
            self::assertTrue($lanes[$lane]['privileged']);
        }
        self::assertFalse($lanes['native']['services']);
        self::assertTrue($lanes['stack-1']['services']);
    }

    public function testAbsoluteNativePathsAndFewerServiceFilesRetainLaneSemantics(): void
    {
        $lanes = Coordinator::partition(
            ['/var/www/html/tests/Unit/NativeTest.php', 'tests/Functional/OnlyTest.php'],
            ['tests/Unit/NativeTest.php' => 'native'],
            8,
        );
        self::assertCount(2, $lanes);
        self::assertArrayHasKey('native', $lanes);
        self::assertArrayHasKey('stack-1', $lanes);
    }

    /**
     * @param array<string,float|int> $weights
     * @param list<string>|null $files the weighted files when null
     * @return array<string,list<string>> files by stack lane
     */
    private static function stackLanes(array $weights, int $workers, ?array $files = null): array
    {
        $files ??= array_keys($weights);
        $lanes = Coordinator::partition($files, [], $workers, '/srv/baander', $weights);
        $assigned = array_merge(...array_column($lanes, 'files'));
        sort($files);
        sort($assigned);
        self::assertSame($files, $assigned, 'Every file lands in exactly one lane.');
        return array_map(static fn(array $lane): array => $lane['files'], $lanes);
    }

    public function testHeaviestServiceFilesAreSpreadFirst(): void
    {
        $weights = [
            'tests/Integration/ATest.php' => 10,
            'tests/Integration/BTest.php' => 9,
            'tests/Integration/CTest.php' => 8,
            'tests/Integration/DTest.php' => 3,
            'tests/Integration/ETest.php' => 2,
            'tests/Integration/FTest.php' => 1,
        ];
        self::assertSame(
            [
                'stack-1' => ['tests/Integration/ATest.php', 'tests/Integration/FTest.php'],
                'stack-2' => ['tests/Integration/BTest.php', 'tests/Integration/ETest.php'],
                'stack-3' => ['tests/Integration/CTest.php', 'tests/Integration/DTest.php'],
            ],
            self::stackLanes($weights, 3),
        );
    }

    public function testEqualWeightsFallBackToPathOrderAndThenTheLowestLane(): void
    {
        $weights = [
            'tests/Integration/BTest.php' => 5,
            'tests/Integration/ATest.php' => 5,
            'tests/Integration/CTest.php' => 5,
            'tests/Functional/DTest.php' => 2,
        ];
        self::assertSame(
            [
                'stack-1' => ['tests/Integration/ATest.php', 'tests/Integration/CTest.php'],
                'stack-2' => ['tests/Functional/DTest.php', 'tests/Integration/BTest.php'],
            ],
            self::stackLanes($weights, 2),
        );
    }

    public function testTheSameInputAlwaysGivesTheSamePartition(): void
    {
        $weights = [];
        for ($index = 0; $index < 40; ++$index) {
            $weights['tests/Integration/Case' . $index . 'Test.php'] = ($index * 7) % 11 + 0.5;
        }
        $files = array_keys($weights);
        $first = Coordinator::partition($files, [], 4, '/srv/baander', $weights);
        self::assertSame($first, Coordinator::partition(array_reverse($files), [], 4, '/srv/baander', array_reverse($weights, true)));
        self::assertSame($first, Coordinator::partition($files, [], 4, '/srv/baander', $weights));
    }

    public function testAFileWithoutAWeightGetsTheMedianWeight(): void
    {
        // The median of 2, 5, 7 and 14 is 6. As zero, the mean (7) or the largest weight the
        // unweighted file would land elsewhere.
        $weights = [
            'tests/Integration/ATest.php' => 5,
            'tests/Integration/BTest.php' => 2,
            'tests/Integration/CTest.php' => 7,
            'tests/Integration/DTest.php' => 14,
        ];
        self::assertSame(
            [
                'stack-1' => ['tests/Integration/BTest.php', 'tests/Integration/DTest.php'],
                'stack-2' => ['tests/Integration/ATest.php', 'tests/Integration/CTest.php', 'tests/Integration/UTest.php'],
            ],
            self::stackLanes($weights, 2, [...array_keys($weights), 'tests/Integration/UTest.php']),
        );
    }

    public function testWeightsApplyToAbsolutePathsUnderTheApplicationRoot(): void
    {
        $lanes = Coordinator::partition(
            ['/srv/baander/tests/Integration/ATest.php', '/srv/baander/tests/Integration/BTest.php', '/srv/baander/tests/Integration/CTest.php'],
            [],
            2,
            '/srv/baander',
            ['tests/Integration/ATest.php' => 1, 'tests/Integration/BTest.php' => 1, 'tests/Integration/CTest.php' => 3],
        );
        self::assertSame(['/srv/baander/tests/Integration/CTest.php'], $lanes['stack-1']['files']);
        self::assertSame(['/srv/baander/tests/Integration/ATest.php', '/srv/baander/tests/Integration/BTest.php'], $lanes['stack-2']['files']);
    }

    public function testWeightManifestNamesExistingTestsWithPositiveWeights(): void
    {
        $root = dirname(__DIR__, 4);
        $weights = json_decode(file_get_contents($root . '/scripts/backend-test-weights.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($weights);
        foreach ($weights as $path => $seconds) {
            self::assertFileExists($root . '/' . $path);
            self::assertStringEndsWith('Test.php', $path);
            self::assertTrue(is_int($seconds) || is_float($seconds), $path);
            self::assertGreaterThan(0, $seconds, $path);
        }
    }

    public function testGeneratorWeighsEachStackFileByItsTestTimePlusThePerFileConstant(): void
    {
        $run = $this->directory . '/artifacts/run';
        mkdir($run, 0700, true);
        $root = dirname(__DIR__, 4);
        $layout = json_decode(file_get_contents($root . '/packages/baander-configuration/resources/application-layout.json'), true, flags: JSON_THROW_ON_ERROR)['root'];
        $manifest = static fn(bool $services): string => json_encode(['files' => [], 'processes' => 1, 'batch' => 1, 'services' => $services, 'privileged' => true], JSON_THROW_ON_ERROR);
        file_put_contents($run . '/stack-1.json', $manifest(true));
        file_put_contents($run . '/ordinary.json', $manifest(false));
        file_put_contents($run . '/stack-1.result.json', '{"status":0}');
        $case = static fn(string $file, string $time): string => '<testcase name="test" class="A" classname="A" file="' . $layout . '/' . $file . '" time="' . $time . '"/>';
        file_put_contents(
            $run . '/stack-1.junit.xml',
            '<testsuites><testsuite name="" time="4.75"><testsuite name="A" file="' . $layout . '/tests/Integration/ATest.php">'
            . $case('tests/Integration/ATest.php', '1.25') . $case('tests/Support/InheritedCases.php', '2.5')
            . '</testsuite>' . $case('tests/Functional/BTest.php', '1.0') . '</testsuite></testsuites>',
        );
        file_put_contents($run . '/ordinary.junit.xml', '<testsuites><testsuite>' . $case('tests/Unit/OrdinaryTest.php', '9.0') . '</testsuite></testsuites>');
        $result = $this->executor->run(
            new ProcessSpec([PHP_BINARY, $root . '/scripts/generate-backend-test-weights.php', '--per-file-seconds=4.5', $this->directory . '/artifacts']),
            new CompletionPolicy(null),
        );
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame(
            ['tests/Functional/BTest.php' => 5.5, 'tests/Integration/ATest.php' => 8.3],
            json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR),
        );
    }

    /** @return iterable<string,array{list<string>}> */
    public static function invalidDiscovery(): iterable
    {
        yield 'empty' => [[]];
        yield 'duplicate' => [['tests/Unit/Test.php', 'tests/Unit/Test.php']];
    }

    /** @param list<string> $files */
    #[DataProvider('invalidDiscovery')]
    public function testInvalidDiscoveryRejected(array $files): void
    {
        $this->expectException(InvalidArgumentException::class);
        Coordinator::partition($files, [], 2);
    }

    public function testWorkerCountBoundaries(): void
    {
        self::assertSame(1, Coordinator::positiveInteger('1', 'workers', 8));
        self::assertSame(8, Coordinator::positiveInteger('8', 'workers', 8));
        foreach (['0', '-1', '9', '1.5', 'two', '', '01', str_repeat('9', 100)] as $value) {
            try {
                Coordinator::positiveInteger($value, 'workers', 8);
                self::fail('Accepted invalid count');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('workers', $error->getMessage());
            }
        }
    }

    public function testNativeManifestNamesExistingTestsWithReasons(): void
    {
        $root = dirname(__DIR__, 4);
        $manifest = json_decode(file_get_contents($root . '/scripts/backend-native-tests.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotEmpty($manifest);
        foreach ($manifest as $path => $reason) {
            self::assertFileExists($root . '/' . $path);
            self::assertStringEndsWith('Test.php', $path);
            self::assertNotSame('', trim($reason));
        }
    }

    /**
     * Swoole keeps state for the rest of the process: Coroutine\run() leaves every runtime hook on,
     * and a server object puts later timers on a repeating SIGALRM, with which PHP's stream
     * timeouts never end. Only the native lane starts a process for each file.
     */
    public function testUnitTestsThatStartCoroutinesOrServersAreInTheNativeManifest(): void
    {
        $root = dirname(__DIR__, 4);
        $manifest = json_decode(file_get_contents($root . '/scripts/backend-native-tests.json'), true, flags: JSON_THROW_ON_ERROR);
        $unlisted = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/tests/Unit', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (!str_ends_with($path, 'Test.php') || isset($manifest[$path])) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (preg_match('/\bCoroutine\\\\run\b|new \\\\?(?:Swoole\\\\)?(?:Http\\\\|WebSocket\\\\)?Server\([\'"]/', $source) === 1) {
                $unlisted[] = $path;
            }
        }
        sort($unlisted);

        self::assertSame([], $unlisted, 'Add these files to scripts/backend-native-tests.json.');
    }

    public function testExpiredAndInterruptedRunsDoNotStartCommands(): void
    {
        $runtime = $this->runtime();
        try {
            $runtime->deadline = -1;
            try {
                $runtime->run([PHP_BINARY, '-r', 'file_put_contents($argv[1], "wrong");', $this->directory . '/started']);
                self::fail('Started expired command');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('timeout', $error->getMessage());
            }
            $runtime->deadline = Runtime::now() + 60;
            $runtime->stopped = true;
            try {
                $runtime->run([PHP_BINARY, '-r', 'file_put_contents($argv[1], "wrong");', $this->directory . '/started']);
                self::fail('Started interrupted command');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('interrupted', $error->getMessage());
            }
            self::assertFileDoesNotExist($this->directory . '/started');
        } finally {
            $runtime->close();
        }
    }

    public function testControlledInterruptionRetainsLogsAfterChildReadiness(): void
    {
        $runtime = $this->runtime();
        $process = null;
        try {
            $ready = $this->directory . '/ready';
            $process = $runtime->startCommand(
                [PHP_BINARY, '-r', 'echo "before timeout"; file_put_contents($argv[1], "ready"); usleep(20000000);', $ready],
                timeout: 30,
                logPath: $this->directory . '/timeout.log',
            );
            $deadline = Runtime::now() + 10;
            while (!is_file($ready) && Runtime::now() < $deadline) {
                usleep(1000);
            }
            self::assertFileExists($ready);
            $process->cancel();
            try {
                $runtime->waitCommand($process, false);
                self::fail('Interruption did not fail');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('interrupted', $error->getMessage());
            }
            self::assertTrue($runtime->stopped);
            self::assertSame('before timeout', file_get_contents($this->directory . '/timeout.log'));
            try {
                $runtime->startLane('later', ['files' => ['tests/Unit/LaterTest.php'], 'processes' => 1, 'batch' => 1, 'services' => true, 'privileged' => true], $this->directory, false);
                self::fail('Started a later lane');
            } catch (CommandFailure $error) {
                self::assertSame(143, $error->getCode());
                self::assertSame([], $runtime->projects);
                self::assertSame([], $runtime->containers);
            }
            try {
                $runtime->run([PHP_BINARY, '-r', 'file_put_contents($argv[1], "wrong");', $this->directory . '/later']);
                self::fail('Started a later command');
            } catch (RuntimeException) {
                self::assertFileDoesNotExist($this->directory . '/later');
            }
        } finally {
            $process?->cancel();
            $runtime->close();
        }
    }

    public function testTimeoutCannotBecomeSuccessWhenTerminatedChildExitsZero(): void
    {
        $runtime = $this->runtime();
        try {
            try {
                $runtime->run(['/bin/sh', '-c', 'trap "exit 0" TERM; while :; do sleep 1; done'], timeout: 0.1, check: false);
                self::fail('Accepted a timed out command');
            } catch (CommandFailure $error) {
                self::assertSame(124, $error->getCode());
                self::assertTrue($error->result->timedOut);
                self::assertSame(0, $error->result->exitCode);
                self::assertTrue($runtime->stopped);
            }
        } finally {
            $runtime->close();
        }
    }

    /** @return array<string,mixed> */
    private function before(): array
    {
        return [
            'php_version' => '8.5.2',
            'binary' => '/usr/local/bin/php',
            'sapi' => 'cli',
            'php_ini' => '/usr/local/etc/php/php.ini',
            'configuration' => [
                '/usr/local/etc/php/php.ini' => 'main',
                Runtime::SWOOLE_LOADER => 'loader',
                '/usr/local/etc/php/conf.d/redis.ini' => 'redis',
            ],
            'extensions' => ['Core', 'redis', 'swoole'],
            'native_symbols' => ['Swoole\\Process'],
            'loader' => "extension=swoole\n",
            'loader_symlink' => false,
            'autoload' => false,
            'xdebug_mode' => 'coverage',
            'xdebug_environment' => 'coverage',
        ];
    }

    public function testDedicatedSwooleRemovalPreservesEveryOtherRuntimeSetting(): void
    {
        $before = $this->before();
        $after = $before;
        unset($after['configuration'][Runtime::SWOOLE_LOADER]);
        $after = array_replace(
            $after,
            ['extensions' => ['Core', 'redis'], 'native_symbols' => [], 'loader' => null, 'autoload' => true],
        );
        Runtime::validateSwooleRuntime($before);
        Runtime::validateSwooleRuntime($before, $after);
        foreach ([
            ['extensions' => ['Core']],
            ['native_symbols' => ['Swoole\\Process']],
            ['configuration' => []],
            ['autoload' => false],
            ['php_version' => '8.6.0'],
            ['xdebug_mode' => 'off'],
            ['xdebug_environment' => 'off'],
            ['loader' => 'extension=swoole'],
        ] as $change) {
            try {
                Runtime::validateSwooleRuntime($before, array_replace($after, $change));
                self::fail('Accepted changed runtime');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Swoole', $error->getMessage());
            }
        }
    }

    public function testUnexpectedSwooleLoaderIsRejectedBeforeRemoval(): void
    {
        foreach ([
            ['loader' => "extension=swoole\nextension=redis"],
            ['loader' => 'extension=other.so'],
            ['loader_symlink' => true],
            ['extensions' => ['Core', 'redis']],
            ['php_ini' => false],
            ['configuration' => []],
        ] as $change) {
            try {
                Runtime::validateSwooleRuntime(array_replace($this->before(), $change));
                self::fail('Accepted unexpected loader');
            } catch (RuntimeException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    public function testInvalidSwooleOptInFailsBeforeArtifactsAreCreated(): void
    {
        foreach (['', 'true', 'yes', '2', '01'] as $value) {
            try {
                Coordinator::main(
                    [],
                    dirname(__DIR__, 4),
                    ['BAANDER_TEST_ARTIFACTS' => $this->directory . '/artifacts', 'BAANDER_TEST_DISABLE_SWOOLE' => $value],
                );
                self::fail('Accepted invalid opt-in');
            } catch (InvalidArgumentException) {
                self::assertDirectoryDoesNotExist($this->directory . '/artifacts');
            }
        }
    }

    /** @return array<string,string> */
    private function fakeEnvironment(string $failure = '', bool $services = false): array
    {
        $bin = $this->directory . '/bin';
        mkdir($bin, 0700);
        $fixture = $bin . '/docker';
        copy(dirname(__DIR__, 4) . '/tests/Support/Tooling/Fixtures/backend-docker.php', $fixture);
        chmod($fixture, 0755);
        return array_replace(
            ProcessEnvironment::clean(),
            [
                'PATH' => $bin . ':' . getenv('PATH'),
                'BACKEND_FAKE_ROOT' => $this->directory,
                'BACKEND_FAIL_STAGE' => $failure,
                'BACKEND_SERVICES' => $services ? '1' : '0',
                'BAANDER_TEST_ARTIFACTS' => $this->directory . '/artifacts',
                'BAANDER_TEST_CHECKOUT_IN_IMAGE' => '1',
                'BAANDER_TEST_HOST_DIRECTORY' => $this->directory . '/host',
            ],
        );
    }

    /** @return list<list<string>> */
    private function commands(): array
    {
        return array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->directory . '/commands.jsonl', FILE_IGNORE_NEW_LINES),
        );
    }

    /** @return list<string> lanes in the order their test runner started */
    private function startedLanes(): array
    {
        $lanes = [];
        foreach ($this->commands() as $arguments) {
            $runner = array_search('scripts/backend-test-runner.php', $arguments, true);
            if ($runner !== false && ($arguments[$runner + 1] ?? null) === 'run') {
                $lanes[] = $arguments[$runner + 3];
            }
        }
        return $lanes;
    }

    /** @return iterable<string,array{string,int}> */
    public static function outcomes(): iterable
    {
        yield 'success' => ['', 0];
        yield 'discovery failure' => ['discover', 5];
        yield 'lane failure' => ['run', 5];
        yield 'finalization failure' => ['finalize', 5];
        yield 'cleanup failure' => ['cleanup', 1];
        yield 'cancellation' => ['cancel', 143];
    }

    #[DataProvider('outcomes')]
    public function testCliPreservesOutcomesLogsTimingAndCleanup(string $failure, int $expected): void
    {
        $environment = $this->fakeEnvironment($failure);
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame($expected, $result->exitCode, $result->stdout . $result->stderr);
        $runs = glob($this->directory . '/artifacts/*');
        self::assertCount(1, $runs);
        self::assertSame(
            $expected,
            json_decode(file_get_contents($runs[0] . '/timing.json'), true, flags: JSON_THROW_ON_ERROR)['status'],
        );
        self::assertFileExists($runs[0] . '/resources.json');
        self::assertFileExists($runs[0] . '/after-cleanup-all-volumes.log');
        self::assertTrue(array_any($this->commands(), static fn(array $args): bool => in_array('rm', $args, true)));
        if ($failure === '') {
            self::assertStringContainsString('lane output retained', file_get_contents($runs[0] . '/ordinary.log'));
            self::assertFileExists($runs[0] . '/run/ordinary.result.json');
            self::assertFileDoesNotExist($runs[0] . '/ordinary/processes.log', 'A lane with a result leaves no process listing.');
        }
        if ($failure === 'discover') {
            self::assertStringContainsString('discover fixture failure', file_get_contents($runs[0] . '/discovery.log'));
        }
    }

    public function testPrimaryFailureSurvivesCleanupFailureWithOwnershipReceipt(): void
    {
        $environment = array_replace($this->fakeEnvironment('discover'), ['BACKEND_FAIL_CLEANUP' => '1']);
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame(5, $result->exitCode, $result->stdout . $result->stderr);
        $run = glob($this->directory . '/artifacts/*')[0];
        self::assertSame(5, json_decode(file_get_contents($run . '/timing.json'), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertFileExists($run . '/ownership.json');
        self::assertStringContainsString('discover fixture failure', file_get_contents($run . '/discovery.log'));
        self::assertStringContainsString('Cleanup failed', $result->stderr);
    }

    public function testComposeAndStandaloneCleanupShareOneBudget(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_CLEANUP_DELAY_MICROSECONDS' => '3000000']);
        $configuration = ToolingConfiguration::resolve(['budgets' => ['cleanup' => 2]], $environment);
        $runtime = new Runtime($this->directory, 60, dirname(__DIR__, 4), $environment, $configuration);
        try {
            $runtime->connect();
            $runtime->startServices('first');
            $runtime->startServices('second');
            $standalone = $runtime->createApp('standalone');
            mkdir($this->directory . '/source', 0700);
            file_put_contents($this->directory . '/source/checkout', 'retained source');
            $runtime->cleanupErrors[] = 'Original qualification failure';
            $before = count($this->commands());
            file_put_contents($this->directory . '/cleanup-started', 'ready');
            self::assertFalse($runtime->cleanup());
            self::assertSame('Original qualification failure', $runtime->cleanupErrors[0]);
            $identityChecks = array_filter(array_slice($this->commands(), $before), static fn(array $arguments): bool => in_array('info', $arguments, true)) |> array_values(...);
            self::assertLessThanOrEqual(1, count($identityChecks), 'Later owners must not receive fresh cleanup budgets after the first expires.');
            self::assertCount(2, glob($this->directory . '/*.ownership.json'));
            self::assertFileExists($this->directory . '/ownership.json');
            self::assertSame('retained source', file_get_contents($this->directory . '/source/checkout'));
            self::assertStringContainsString('Cannot remove prepared checkout ' . $this->directory . '/source', implode("\n", $runtime->cleanupErrors));
            $state = json_decode(file_get_contents($this->directory . '/state.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(2, $state['projects']);
            self::assertArrayHasKey($standalone, $state['containers']);
            self::assertStringContainsString('expired', implode("\n", $runtime->cleanupErrors));
        } finally {
            $runtime->close();
        }
    }

    public function testServiceLanesUseDisjointComposeProjectsAndExplicitCleanup(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BAANDER_TEST_PROCESSES' => '2']);
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $projects = [];
        foreach ($this->commands() as $arguments) {
            if (in_array('down', $arguments, true)) {
                $projects[] = $arguments[array_search('--project-name', $arguments, true) + 1];
                self::assertContains('--volumes', $arguments);
                self::assertContains('--remove-orphans', $arguments);
            }
        }
        self::assertCount(2, array_unique($projects));
        $setups = array_merge(...$this->commands())
            |> (static fn(array $arguments): array => array_filter($arguments, static fn(string $argument): bool => str_contains($argument, 'doctrine:migrations:migrate')));
        self::assertCount(2, $setups);
        foreach ($setups as $script) {
            self::assertLessThan(strpos($script, 'bin/console'), strpos($script, 'export XDEBUG_MODE=off'));
        }
        $run = glob($this->directory . '/artifacts/*')[0];
        foreach ($projects as $project) {
            self::assertStringContainsString('compose log', file_get_contents($run . '/' . $project . '.compose.log'));
        }
        foreach (['stack-1', 'stack-2'] as $lane) {
            self::assertFileExists($run . '/run/' . $lane . '.result.json');
            $log = file_get_contents($run . '/' . $lane . '.log');
            self::assertStringContainsString('service setup retained', $log);
            self::assertStringContainsString('lane output retained', $log);
        }
        $resources = json_decode(file_get_contents($run . '/resources.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertContains('anonymous-fixture-volume', $resources['volumes']);
    }

    public function testCoverageCacheReachesEveryLaneAndStaysOutOfTheCollectedArtifacts(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BACKEND_COVERAGE' => '1', 'BAANDER_TEST_PROCESSES' => '2']);
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $run = glob($this->directory . '/artifacts/*')[0];
        foreach (['ordinary', 'stack-1', 'stack-2'] as $lane) {
            $record = json_decode(file_get_contents($run . '/run/' . $lane . '.result.json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertTrue($record['cache'], $lane . ' ran without the warmed cache');
            self::assertFileExists($run . '/' . $lane . '/' . $lane . '.result.json');
            self::assertDirectoryDoesNotExist($run . '/' . $lane . '/phpunit-cache');
        }
    }

    public function testLaneLogsKeepParaTestProgress(): void
    {
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $this->fakeEnvironment(services: true), processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $discovery = array_find($this->commands(), static fn(array $arguments): bool => in_array('discover', $arguments, true));
        self::assertIsArray($discovery);
        self::assertNotContains('--no-progress', $discovery);
    }

    public function testServiceLanesRunBesideTheOrdinaryLane(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BACKEND_LANE_RENDEZVOUS' => '1', 'BAANDER_TEST_PROCESSES' => '2']);
        // Three lanes and two fake stacks take about 80 seconds, close to the 120-second bound
        // the other command tests share.
        $executor = new EngineExecutor(ExecutionContext::bounded(300, getenv()));
        try {
            $result = $executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        } finally {
            $executor->close();
        }
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(['stack-1', 'stack-2', 'ordinary'], $this->startedLanes());
        $run = glob($this->directory . '/artifacts/*')[0];
        foreach (['ordinary', 'stack-1', 'stack-2'] as $lane) {
            self::assertFileExists($run . '/run/' . $lane . '.result.json');
        }
    }

    public function testTheNativeLaneStartsFirstAndRunsBesideTheOthersWithFourWorkers(): void
    {
        $this->allowSeveralRuns();
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BACKEND_NATIVE' => '1', 'BACKEND_LANE_RENDEZVOUS' => '1', 'BAANDER_TEST_PROCESSES' => '4']);
        $result = $this->backend($environment);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(['native', 'stack-1', 'stack-2', 'ordinary'], $this->startedLanes());
    }

    public function testTheNativeLaneWaitsForTheOrdinaryLaneWithThreeWorkers(): void
    {
        $result = $this->backend(array_replace($this->fakeEnvironment(), ['BACKEND_NATIVE' => '1', 'BAANDER_TEST_PROCESSES' => '3']));
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(['ordinary', 'native'], $this->startedLanes());
    }

    public function testOneWorkerStartsTheServiceLaneAfterTheOrdinaryLaneFinishes(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BAANDER_TEST_PROCESSES' => '1']);
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(['ordinary', 'stack-1'], $this->startedLanes());
    }

    public function testACompleteRunWaitsForTheOneBeforeItAndASelectionOfTestsDoesNot(): void
    {
        $this->allowSeveralRuns();
        $environment = $this->fakeEnvironment();
        $turn = HostTurn::take($environment['BAANDER_TEST_HOST_DIRECTORY'], '/srv/other', static function (): void {});

        $selection = $this->backend($environment, arguments: ['tests/Unit/FixtureTest.php']);
        self::assertSame(0, $selection->exitCode, $selection->stdout . $selection->stderr);
        $commands = count($this->commands());

        $log = $this->directory . '/complete.log';
        $complete = $this->executor->start(new ProcessSpec([...self::suite(), '--random-seed', '7'], environment: $environment, logPath: $log, processGroup: true, replaceEnvironment: true));
        $deadline = microtime(true) + 30;
        while (!str_contains((string) @file_get_contents($log), 'in /srv/other') && microtime(true) < $deadline) {
            $this->executor->pump();
            usleep(20_000);
        }
        self::assertCount($commands, $this->commands(), 'It asked nothing of Docker while it waited.');
        $turn->release();
        $result = $this->executor->wait($complete, new CompletionPolicy(null));
        self::assertSame(0, $result->exitCode, (string) file_get_contents($log));
        self::assertStringContainsString("The other run ended; starting.\nBackend artifacts: ", (string) file_get_contents($log));
    }

    /** Several coordinator runs in one test take longer than the 120-second bound one run gets. */
    private function allowSeveralRuns(): void
    {
        $this->executor->close();
        $this->executor = new EngineExecutor(ExecutionContext::bounded(300, getenv()));
    }

    /**
     * @param array<string,string> $environment
     * @param list<string> $arguments
     */
    private function backend(array $environment, ?string $script = null, array $arguments = []): ProcessResult
    {
        $command = $script === null ? self::suite() : [PHP_BINARY, dirname(__DIR__, 4) . '/scripts/' . $script];
        return $this->executor->run(new ProcessSpec([...$command, ...$arguments], environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
    }

    /** @return list<string> the backend suite started through the test command */
    private static function suite(): array
    {
        return [PHP_BINARY, dirname(__DIR__, 4) . '/scripts/test.php', 'run', 'backend'];
    }

    /** @return array<string,mixed> */
    private static function timing(string $artifacts): array
    {
        return json_decode(file_get_contents($artifacts . '/timing.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<int,list<string>> the backend runner commands of one mode by their position among all Docker commands */
    private function runnerCommands(string $mode): array
    {
        return array_filter($this->commands(), static function (array $arguments) use ($mode): bool {
            $runner = array_search('scripts/backend-test-runner.php', $arguments, true);
            return $runner !== false && ($arguments[$runner + 1] ?? null) === $mode;
        });
    }

    public function testALaneSelectionRunsOnlyItsLanesAndLeavesFinalizationToTheMerge(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BAANDER_TEST_LANES' => 'stack-2, ordinary', 'BAANDER_TEST_RUN_ID' => self::RUN_ID]);
        $result = $this->backend($environment);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        self::assertStringContainsString('Lane selection: stack-2, ordinary (lanes of this run: ordinary, stack-1, stack-2); seed 1; run id ' . self::RUN_ID, $result->stdout);
        self::assertSame(['stack-2', 'ordinary'], $this->startedLanes());
        self::assertContains('--run-id=' . self::RUN_ID, current($this->runnerCommands('discover')));
        self::assertSame([], $this->runnerCommands('finalize'));
        $run = glob($this->directory . '/artifacts/*')[0];
        foreach (['ordinary', 'stack-1', 'stack-2'] as $lane) {
            self::assertFileExists($run . '/run/' . $lane . '.json');
        }
        self::assertFileDoesNotExist($run . '/run/stack-1.result.json');
        self::assertSame(['status' => 0, 'image' => 'sha256:' . str_repeat('a', 64), 'lanes' => ['ordinary', 'stack-2']], array_intersect_key(self::timing($run), ['status' => true, 'image' => true, 'lanes' => true]));
    }

    public function testASelectedLaneThatFailsFailsTheShard(): void
    {
        $result = $this->backend(array_replace($this->fakeEnvironment('run'), ['BAANDER_TEST_LANES' => 'ordinary']));
        self::assertSame(5, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame([], $this->runnerCommands('finalize'));
        $run = glob($this->directory . '/artifacts/*')[0];
        self::assertSame(5, self::timing($run)['status']);
        self::assertStringContainsString('FixtureTest::testHangs', (string) file_get_contents($run . '/ordinary/started/7.log'));
        self::assertStringContainsString('do_epoll_wait', (string) file_get_contents($run . '/ordinary/processes.log'));
    }

    /** @return iterable<string,array{array<string,string>}> */
    public static function invalidShardSettings(): iterable
    {
        yield 'stack lane beyond the workers' => [['BAANDER_TEST_LANES' => 'ordinary,stack-3']];
        yield 'unknown lane' => [['BAANDER_TEST_LANES' => 'finalize']];
        yield 'short run id' => [['BAANDER_TEST_RUN_ID' => '0123']];
        yield 'uppercase run id' => [['BAANDER_TEST_RUN_ID' => strtoupper(self::RUN_ID)]];
    }

    /** @param array<string,string> $settings */
    #[DataProvider('invalidShardSettings')]
    public function testInvalidShardSettingsAreUsageErrorsBeforeAnyDockerCall(array $settings): void
    {
        $result = $this->backend(array_replace($this->fakeEnvironment(), $settings));
        self::assertSame(2, $result->exitCode, $result->stdout . $result->stderr);
        self::assertFileDoesNotExist($this->directory . '/commands.jsonl');
        self::assertDirectoryDoesNotExist($this->directory . '/artifacts');
    }

    public function testShardsWithDifferentWorkerCountsWriteDifferentManifests(): void
    {
        $this->allowSeveralRuns();
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BAANDER_TEST_LANES' => 'ordinary']);
        $manifests = [];
        foreach (['1', '2'] as $workers) {
            $artifacts = $this->directory . '/workers-' . $workers;
            $result = $this->backend(array_replace($environment, ['BAANDER_TEST_PROCESSES' => $workers, 'BAANDER_TEST_ARTIFACTS' => $artifacts]));
            self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
            foreach (glob(glob($artifacts . '/*')[0] . '/run/*.json') as $path) {
                if (!str_ends_with($path, '.result.json') && basename($path) !== 'discovery.json') {
                    $manifests[$workers][basename($path)] = file_get_contents($path);
                }
            }
        }
        self::assertSame(['ordinary.json', 'stack-1.json'], array_keys($manifests['1']));
        self::assertSame(['ordinary.json', 'stack-1.json', 'stack-2.json'], array_keys($manifests['2']));
    }

    public function testShardsMergeIntoOneFinalizedRunTimedByTheSlowestShard(): void
    {
        $this->allowSeveralRuns();
        $environment = array_replace($this->fakeEnvironment(services: true), ['BACKEND_SERVICES' => 'mixed', 'BACKEND_COVERAGE' => '1', 'BAANDER_TEST_RUN_ID' => self::RUN_ID]);
        $shards = [];
        foreach (['ordinary,stack-1', 'stack-2'] as $index => $selection) {
            $result = $this->backend(array_replace($environment, ['BAANDER_TEST_LANES' => $selection, 'BAANDER_TEST_ARTIFACTS' => $this->directory . '/shard-' . $index]));
            self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
            $shards[] = glob($this->directory . '/shard-' . $index . '/*')[0];
        }
        $result = $this->backend(array_replace($environment, ['BAANDER_TEST_ARTIFACTS' => $this->directory . '/merged']), 'merge-backend-shards.php', $shards);
        self::assertSame(0, $result->exitCode, $result->stdout . $result->stderr);
        $merges = $this->runnerCommands('merge');
        self::assertCount(1, $merges);
        $merge = current($merges);
        self::assertSame([Runtime::RUN_DIRECTORY, '/tmp/baander-shards/1', '/tmp/baander-shards/2'], array_slice($merge, array_search('merge', $merge, true) + 1));
        $finalizations = $this->runnerCommands('finalize');
        self::assertCount(1, $finalizations);
        self::assertGreaterThan(array_key_first($merges), array_key_first($finalizations));
        $merged = glob($this->directory . '/merged/*')[0];
        foreach (['ordinary', 'stack-1', 'stack-2'] as $lane) {
            self::assertFileExists($merged . '/run/' . $lane . '.result.json');
        }
        self::assertDirectoryExists($shards[0] . '/run/phpunit-cache');
        self::assertDirectoryDoesNotExist($merged . '/shards/1/phpunit-cache');
        $timings = array_map(self::timing(...), $shards);
        $timing = self::timing($merged);
        self::assertSame(0, $timing['status']);
        $slowest = max(array_column($timings, 'elapsed'));
        self::assertSame($slowest, $timing['elapsed']);
        self::assertSame(['ordinary', 'stack-1', 'stack-2'], $timing['lanes']);
        self::assertSame(
            [
                ['artifacts' => $shards[0], 'status' => 0, 'elapsed' => $timings[0]['elapsed'], 'lanes' => ['ordinary', 'stack-1']],
                ['artifacts' => $shards[1], 'status' => 0, 'elapsed' => $timings[1]['elapsed'], 'lanes' => ['stack-2']],
            ],
            $timing['shards'],
        );
    }

    /** @return iterable<string,array{array<string,mixed>,string}> */
    public static function shardsThatCannotMerge(): iterable
    {
        yield 'timed out shard' => [['status' => 124], 'Shard did not pass: %s/second (status 124)'];
        yield 'shard on another image' => [['image' => 'sha256:' . str_repeat('c', 64)], 'Shards ran on different images'];
    }

    /** @param array<string,mixed> $change */
    #[DataProvider('shardsThatCannotMerge')]
    public function testMergeRejectsShardsBeforeAnyDockerCall(array $change, string $message): void
    {
        $this->writeShard('first', []);
        $this->writeShard('second', $change);
        $result = $this->backend(array_replace($this->fakeEnvironment(), ['BAANDER_TEST_ARTIFACTS' => $this->directory . '/merged']), 'merge-backend-shards.php', [$this->directory . '/first', $this->directory . '/second']);
        self::assertSame(1, $result->exitCode, $result->stdout . $result->stderr);
        self::assertStringContainsString(sprintf($message, $this->directory), $result->stderr);
        self::assertFileDoesNotExist($this->directory . '/commands.jsonl');
        self::assertDirectoryDoesNotExist($this->directory . '/merged');
    }

    public function testMergeRunsOnTheShardsImage(): void
    {
        $other = ['image' => 'sha256:' . str_repeat('c', 64)];
        $this->writeShard('first', $other);
        $this->writeShard('second', $other);
        $result = $this->backend(array_replace($this->fakeEnvironment(), ['BAANDER_TEST_ARTIFACTS' => $this->directory . '/merged']), 'merge-backend-shards.php', [$this->directory . '/first', $this->directory . '/second']);
        self::assertSame(1, $result->exitCode, $result->stdout . $result->stderr);
        self::assertStringContainsString("The merge image sha256:" . str_repeat('a', 64) . " is not the shards' image sha256:" . str_repeat('c', 64), $result->stderr);
        self::assertSame([], $this->runnerCommands('merge'));
    }

    /** @param array<string,mixed> $change */
    private function writeShard(string $name, array $change): void
    {
        mkdir($this->directory . '/' . $name . '/run', 0700, true);
        $timing = array_replace(['status' => 0, 'elapsed' => 12.5, 'workers' => 2, 'image' => 'sha256:' . str_repeat('a', 64), 'lanes' => [$name === 'first' ? 'ordinary' : 'stack-1']], $change);
        file_put_contents($this->directory . '/' . $name . '/timing.json', json_encode($timing, JSON_THROW_ON_ERROR));
    }

    public function testDefaultDatabaseImageIsBuiltFromTheCheckout(): void
    {
        $environment = $this->fakeEnvironment(services: true);
        $root = dirname(__DIR__, 4);
        $configuration = ToolingConfiguration::resolve([], $environment);
        $default = $configuration->images->role('postgres')->reference;
        $runtime = new Runtime($this->directory, 60, $root, $environment, $configuration);
        try {
            $runtime->connect();
            $project = $runtime->startServices('stack-1');
            $image = 'sha256:' . str_repeat('b', 64);
            self::assertSame($image, $runtime->projectEnvironments[$project]['BAANDER_TEST_POSTGRES_IMAGE']);
            $build = array_find($this->commands(), static fn(array $arguments): bool => in_array('build', $arguments, true));
            self::assertIsArray($build);
            self::assertContains($root . '/docker/postgres/Dockerfile', $build);
            self::assertSame($root . '/docker', $build[array_key_last($build)]);
            $tag = $build[array_search('--tag', $build, true) + 1];
            self::assertMatchesRegularExpression('~^' . preg_quote(preg_replace('~:[^:/]+$~', '', $default), '~') . ':build-[0-9a-f]{12}$~D', $tag);
            self::assertNotSame($default, $tag);
        } finally {
            $runtime->cleanup();
            $runtime->close();
        }
    }

    public function testSelectedDatabaseImageIsUsedWithoutABuild(): void
    {
        $environment = array_replace($this->fakeEnvironment(services: true), ['BAANDER_TEST_POSTGRES_IMAGE' => 'registry.baander.app/database:selected']);
        $runtime = new Runtime($this->directory, 60, dirname(__DIR__, 4), $environment, ToolingConfiguration::resolve([], $environment));
        try {
            $runtime->connect();
            $project = $runtime->startServices('stack-1');
            self::assertSame('sha256:' . str_repeat('a', 64), $runtime->projectEnvironments[$project]['BAANDER_TEST_POSTGRES_IMAGE']);
            self::assertFalse(array_any($this->commands(), static fn(array $arguments): bool => in_array('build', $arguments, true)));
            self::assertTrue(array_any($this->commands(), static fn(array $arguments): bool => in_array('registry.baander.app/database:selected', $arguments, true)));
        } finally {
            $runtime->cleanup();
            $runtime->close();
        }
    }

    public function testFailedInventoryRetainsOwnedProjectsAndWritesFailedTiming(): void
    {
        $environment = $this->fakeEnvironment('inventory', true);
        $result = $this->executor->run(new ProcessSpec(self::suite(), environment: $environment, processGroup: true, replaceEnvironment: true), new CompletionPolicy(null));
        self::assertSame(8, $result->exitCode);
        self::assertStringContainsString('Cleanup failed', $result->stderr);
        $removals = array_filter($this->commands(), static fn(array $arguments): bool => in_array('down', $arguments, true));
        self::assertCount(0, $removals);
        self::assertCount(1, glob(glob($this->directory . '/artifacts/*')[0] . '/*.ownership.json'));
        $run = glob($this->directory . '/artifacts/*')[0];
        self::assertSame(8, json_decode(file_get_contents($run . '/timing.json'), true, flags: JSON_THROW_ON_ERROR)['status']);
        self::assertStringContainsString('inventory fixture failure', file_get_contents($run . '/after-cleanup-all-volumes.log'));
        $logs = glob($run . '/before-cleanup-*-volumes.log');
        self::assertNotEmpty($logs);
        self::assertStringContainsString('inventory fixture failure', file_get_contents($logs[0]));
    }

    public function testAlternateApplicationLayoutReachesArchiveProvisioningAndNativePartition(): void
    {
        $environment = array_replace($this->fakeEnvironment(), ['BACKEND_APP_HOME' => '/srv/baander']);
        $root = $this->directory . '/source';
        mkdir($root . '/packages/baander-configuration/resources', 0700, true);
        file_put_contents($root . '/packages/baander-configuration/resources/application-layout.json', '{"version":1,"root":"/srv/baander"}');
        $runtime = new Runtime($this->directory, 30, $root, $environment);
        try {
            $runtime->connect();
            $runtime->archive = $this->directory . '/checkout.tar';
            file_put_contents($runtime->archive, 'archive fixture');
            $runtime->createApp('alternate');
            $commands = $this->commands();
            $creation = current(array_filter($commands, static fn(array $args): bool => in_array('create', $args, true)));
            self::assertSame('/srv/baander', $creation[array_search('--workdir', $creation, true) + 1]);
            self::assertContains('sha256:' . str_repeat('a', 64), $creation);
            $provision = current(array_filter($commands, static fn(array $args): bool => array_any($args, static fn(string $arg): bool => str_contains($arg, 'tar -xf'))));
            self::assertStringContainsString("tar -xf /tmp/checkout.tar -C '/srv/baander'", $provision[array_key_last($provision)]);
            self::assertStringContainsString("cp '/srv/baander'/.env.example '/srv/baander'/.env", $provision[array_key_last($provision)]);
            self::assertStringNotContainsString('/var/www/html', $provision[array_key_last($provision)]);
            $lanes = Coordinator::partition(['/srv/baander/tests/Unit/NativeTest.php'], ['tests/Unit/NativeTest.php' => 'native'], 2, $runtime->layout->root);
            self::assertArrayHasKey('native', $lanes);
            self::assertTrue($runtime->cleanup());
        } finally {
            $runtime->close();
        }
    }

    /** @return iterable<string,array{array<string,string>,string,string}> */
    public static function dockerTargets(): iterable
    {
        yield 'explicit context' => [
            [
                'BAANDER_TEST_DOCKER_CONTEXT' => 'selected',
                'DOCKER_CONTEXT' => 'ambient',
                'DOCKER_HOST' => 'tcp://docker.baander.app:2376',
            ],
            '--context',
            'selected',
        ];
        yield 'environment context' => [
            ['DOCKER_CONTEXT' => 'ambient', 'DOCKER_HOST' => 'tcp://docker.baander.app:2376'],
            '--context',
            'ambient',
        ];
        yield 'environment host' => [
            [
                'DOCKER_HOST' => 'tcp://docker.baander.app:2376',
                'DOCKER_TLS_VERIFY' => '1',
                'DOCKER_CERT_PATH' => '/tmp/baander-docker-certificates',
            ],
            '--host',
            'tcp://docker.baander.app:2376',
        ];
        yield 'current context' => [[], '--context', 'fixture-current'];
    }

    /** @param array<string,string> $settings */
    #[DataProvider('dockerTargets')]
    public function testDockerTargetPrecedenceAndCleanupStayPinned(array $settings, string $option, string $target): void
    {
        $environment = array_replace($this->fakeEnvironment(), $settings);
        $previousPath = getenv('PATH');
        putenv('PATH=' . $environment['PATH']);
        $runtime = $this->runtime($environment);
        try {
            $runtime->connect();
            $first = $this->commands();
            $selectedHost = $option === '--host' ? $target : 'unix:///baander.app/' . $target . '.sock';
            $operational = array_values(array_filter($first, static fn(array $args): bool => $args[0] === '--host'));
            self::assertNotEmpty($operational);
            self::assertSame($selectedHost, $operational[0][1]);
            if ($option === '--host') {
                self::assertContains('--tlsverify', $operational[0]);
                $observed = json_decode(file_get_contents($this->directory . '/docker-environment.json'), true, flags: JSON_THROW_ON_ERROR);
                self::assertFalse($observed['tls']);
                self::assertFalse($observed['certificates']);
            }
            $runtime->createApp('target');
            $runtime->stopped = true;
            $runtime->deadline = -1;
            self::assertTrue($runtime->cleanup());
            foreach ($this->commands() as $arguments) {
                if (($arguments[0] ?? '') !== 'context') {
                    self::assertSame(['--host', $selectedHost], array_slice($arguments, 0, 2));
                }
            }
        } finally {
            $runtime->close();
            putenv($previousPath === false ? 'PATH' : 'PATH=' . $previousPath);
        }
    }
}

<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Configuration\Suites\SuiteFile;
use Baander\DevCi\Suites\Command;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The repository catalog's presets, run through recording drivers. */
final class PresetTest extends TestCase
{
    private const array OBSERVED = ['BAANDER_TEST_DEV_SOURCE_BIND', 'BAANDER_TEST_OPERATOR_IN_CONTAINER', 'BAANDER_TOOLING_TARGET_FILE'];

    /** @var list<array{string,list<string>,array<string,string|false>}> */
    private array $calls = [];
    /** @var array<string,string|false> */
    private array $saved = [];
    /** @var resource */
    private $errors;

    protected function setUp(): void
    {
        foreach (self::OBSERVED as $name) {
            $this->saved[$name] = getenv($name);
        }
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($errors);
        $this->errors = $errors;
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /**
     * Every driver the repository catalog names records its arguments and the observed variables.
     *
     * @param array<string,Closure(list<string>,Command):int> $overrides
     * @return array<string,Closure(list<string>,Command):int>
     */
    private function drivers(array $overrides = []): array
    {
        $drivers = [];
        foreach (array_unique(array_column(SuiteFile::load()->entries, 'driver')) as $driver) {
            $drivers[(string) $driver] = function (array $arguments) use ($driver): int {
                $observed = [];
                foreach (self::OBSERVED as $name) {
                    $observed[$name] = getenv($name);
                }
                $this->calls[] = [(string) $driver, $arguments, $observed];
                return 0;
            };
        }
        return [...$drivers, ...$overrides];
    }

    /**
     * @param list<string> $arguments
     * @param array<string,Closure(list<string>,Command):int> $overrides
     */
    private function command(array $arguments, array $overrides = []): int
    {
        $output = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        return new Command(dirname(__DIR__, 4), $this->drivers($overrides), [], output: $output, errors: $this->errors)->main($arguments);
    }

    /** @return list<array{string,list<string>}> */
    private function arguments(): array
    {
        return array_map(static fn(array $call): array => [$call[0], $call[1]], $this->calls);
    }

    public function testUnitSelectsItsSuitesBeforeTheCallersArguments(): void
    {
        self::assertSame(0, $this->command(['run', 'unit']));
        self::assertSame(0, $this->command(['run', 'unit', '--filter', 'SomeTest']));
        self::assertSame([
            ['backend', ['--testsuite', 'Unit,StaticAnalysisRules']],
            ['backend', ['--testsuite', 'Unit,StaticAnalysisRules', '--filter', 'SomeTest']],
        ], $this->arguments());
    }

    public function testFunctionalRunsTheFunctionalTreeOnlyWhenGivenNoArguments(): void
    {
        self::assertSame(0, $this->command(['run', 'functional']));
        self::assertSame(0, $this->command(['run', 'functional', 'tests/Functional/Auth']));
        self::assertSame([['backend', ['tests/Functional']], ['backend', ['tests/Functional/Auth']]], $this->arguments());
    }

    public function testAPresetsEnvironmentReachesItsBaseAndLeavesTheCallersValuesInPlace(): void
    {
        putenv('BAANDER_TEST_DEV_SOURCE_BIND=0');
        putenv('BAANDER_TEST_OPERATOR_IN_CONTAINER');
        self::assertSame(0, $this->command(['run', 'dev-worker-source']));
        self::assertSame('worker-operator', $this->calls[0][0]);
        self::assertSame('1', $this->calls[0][2]['BAANDER_TEST_DEV_SOURCE_BIND']);
        self::assertSame('1', $this->calls[0][2]['BAANDER_TEST_OPERATOR_IN_CONTAINER']);
        self::assertSame('0', getenv('BAANDER_TEST_DEV_SOURCE_BIND'));
        self::assertFalse(getenv('BAANDER_TEST_OPERATOR_IN_CONTAINER'));

        $failing = ['worker-operator' => static fn(): int => throw new RuntimeException('The operator failed.')];
        self::assertSame(1, $this->command(['run', 'dev-worker-source'], $failing));
        self::assertSame('0', getenv('BAANDER_TEST_DEV_SOURCE_BIND'));
        self::assertFalse(getenv('BAANDER_TEST_OPERATOR_IN_CONTAINER'));
    }

    public function testAChainPartRunsAPresetWithTheChainsVariablesAndNoSummaryOfItsOwn(): void
    {
        $chain = static fn(array $arguments, Command $command): int => $command->call(
            'dev-worker-source',
            [],
            ['BAANDER_TOOLING_TARGET_FILE' => '/disposable/target.json', 'BAANDER_TEST_DEV_SOURCE_BIND' => '0'],
        );
        self::assertSame(0, $this->command(['run', 'dev-environment', '--components-only'], ['dev-environment' => $chain]));
        self::assertSame(
            ['BAANDER_TEST_DEV_SOURCE_BIND' => '1', 'BAANDER_TEST_OPERATOR_IN_CONTAINER' => '1', 'BAANDER_TOOLING_TARGET_FILE' => '/disposable/target.json'],
            $this->calls[0][2],
        );
        self::assertSame($this->saved['BAANDER_TOOLING_TARGET_FILE'], getenv('BAANDER_TOOLING_TARGET_FILE'));
        rewind($this->errors);
        self::assertSame(1, substr_count((string) stream_get_contents($this->errors), 'scripts/test.php run'));
    }

    public function testTheBrowserPresetsRefuseAnUnsupportedEngineBeforeStartingAnything(): void
    {
        $directory = sys_get_temp_dir() . '/baander-suite-preset-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($directory . '/bin');
        file_put_contents($directory . '/bin/docker', "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg($directory . '/docker.log') . "\nexit 1\n");
        chmod($directory . '/bin/docker', 0755);
        $executor = new EngineExecutor(ExecutionContext::bounded(120, getenv()));
        try {
            foreach (['two-command-deployment', 'movie-endpoint-browser', 'movie-recovery-browser'] as $preset) {
                $result = $executor->run(new ProcessSpec(
                    [PHP_BINARY, dirname(__DIR__, 4) . '/scripts/test.php', 'run', $preset],
                    environment: [
                        ...ProcessEnvironment::clean(),
                        'PATH' => $directory . '/bin:' . getenv('PATH'),
                        'BAANDER_TEST_IMAGE' => 'baander.app/worker:fixture',
                        'BAANDER_TEST_BROWSER_ENGINE' => 'webkit',
                    ],
                    processGroup: true,
                    replaceEnvironment: true,
                ), new CompletionPolicy(null));
                self::assertSame(64, $result->exitCode, $preset . ': ' . $result->stderr);
                self::assertStringStartsWith("BAANDER_TEST_BROWSER_ENGINE must be chromium or firefox.\nscripts/test.php run " . $preset . ': failed (exit 64)', $result->stderr);
            }
            self::assertFileDoesNotExist($directory . '/docker.log');
        } finally {
            $executor->close();
            Collector::remove($directory);
        }
    }
}

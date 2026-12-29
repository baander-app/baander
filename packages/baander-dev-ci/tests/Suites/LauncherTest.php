<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Configuration\Suites\SuiteFile;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Starts `scripts/test.php` as a process, with a fake `docker` on PATH for the backend suite. */
final class LauncherTest extends TestCase
{
    private const string SUMMARY = '/^scripts\/test\.php run (\S+): (passed|failed) \(exit (\d+)\) in \d+\.\d s$/D';

    private string $directory;
    private EngineExecutor $executor;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-suite-launcher-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->directory);
        $this->executor = new EngineExecutor(ExecutionContext::bounded(120, getenv()));
    }

    protected function tearDown(): void
    {
        $this->executor->close();
        Collector::remove($this->directory);
    }

    /** @return array<string,string> */
    private function fakeEnvironment(string $failure = ''): array
    {
        $bin = $this->directory . '/bin';
        PrivateDirectory::prepare($bin);
        $fixture = $bin . '/docker';
        copy(dirname(__DIR__, 4) . '/tests/Support/Tooling/Fixtures/backend-docker.php', $fixture);
        chmod($fixture, 0755);
        return array_replace(
            ProcessEnvironment::clean(),
            [
                'PATH' => $bin . ':' . getenv('PATH'),
                'BACKEND_FAKE_ROOT' => $this->directory,
                'BACKEND_FAIL_STAGE' => $failure,
                'BACKEND_SERVICES' => '0',
                'BAANDER_TEST_ARTIFACTS' => $this->directory . '/artifacts',
                // Or the launched run waits for a real one on this machine.
                'BAANDER_TEST_HOST_DIRECTORY' => $this->directory . '/host',
                'BAANDER_TEST_CHECKOUT_IN_IMAGE' => '1',
            ],
        );
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     */
    private function launch(array $arguments, array $environment): ProcessResult
    {
        return $this->executor->run(
            new ProcessSpec(
                [PHP_BINARY, dirname(__DIR__, 4) . '/scripts/test.php', ...$arguments],
                environment: $environment,
                processGroup: true,
                replaceEnvironment: true,
            ),
            new CompletionPolicy(null),
        );
    }

    /** @return array{string,string,int} the summarized suite, its verdict and exit code */
    private static function summary(ProcessResult $result): array
    {
        $lines = rtrim($result->stderr, "\n") |> (static fn(string $stderr): array => explode("\n", $stderr));
        self::assertMatchesRegularExpression(self::SUMMARY, (string) end($lines), $result->stderr);
        preg_match(self::SUMMARY, (string) end($lines), $match);
        return [$match[1], $match[2], (int) $match[3]];
    }

    /** @return iterable<string,array{string,int}> the outcomes the former backend script pins in BackendCoordinatorTest */
    public static function backendOutcomes(): iterable
    {
        yield 'success' => ['', 0];
        yield 'discovery failure' => ['discover', 5];
        yield 'cancellation' => ['cancel', 143];
    }

    #[DataProvider('backendOutcomes')]
    public function testRunKeepsTheBackendOutcomeAndAddsOnlyASummaryLine(string $failure, int $expected): void
    {
        $result = $this->launch(['run', 'backend'], $this->fakeEnvironment($failure));
        self::assertSame($expected, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(['backend', $expected === 0 ? 'passed' : 'failed', $expected], self::summary($result));
        self::assertStringContainsString('Backend artifacts: ' . $this->directory . '/artifacts/', $result->stdout);
        self::assertStringNotContainsString('scripts/test.php', $result->stdout);
        self::assertSame(1, substr_count($result->stderr, 'scripts/test.php run'));
        $runs = glob($this->directory . '/artifacts/*') ?: [];
        self::assertCount(1, $runs);
        $timing = file_get_contents($runs[0] . '/timing.json');
        self::assertIsString($timing);
        self::assertSame($expected, json_decode($timing, true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    public function testInvalidBackendSettingsExitTwoBeforeAnyDockerCall(): void
    {
        $result = $this->launch(['run', 'backend'], [...$this->fakeEnvironment(), 'BAANDER_TEST_LANES' => 'finalize']);
        self::assertSame(2, $result->exitCode, $result->stdout . $result->stderr);
        self::assertSame(['backend', 'failed', 2], self::summary($result));
        self::assertFileDoesNotExist($this->directory . '/commands.jsonl');
        self::assertDirectoryDoesNotExist($this->directory . '/artifacts');
    }

    public function testListNamesEveryRunnableCatalogEntry(): void
    {
        $result = $this->launch(['list'], [...ProcessEnvironment::clean(), 'CI' => '1']);
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('', $result->stderr);
        foreach (SuiteFile::load()->entries as $id => $entry) {
            $listed = preg_match('/^' . preg_quote($id, '/') . '$/m', $result->stdout) === 1;
            self::assertSame(in_array($entry['kind'], ['suite', 'preset', 'shell'], true), $listed, $id);
        }
    }

    public function testTheLiveCapacityFixtureHookKeepsStandardOutputForItsJsonLines(): void
    {
        $cases = [
            [[], 2, "Usage: php scripts/test.php hook live-capacity-fixture MANIFEST\n"],
            [[$this->directory . '/missing-manifest.json'], 1, "Capacity manifest must be a private file owned by the current user.\n"],
        ];
        foreach ($cases as [$arguments, $status, $error]) {
            $result = $this->launch(['hook', 'live-capacity-fixture', ...$arguments], ProcessEnvironment::clean());
            self::assertSame($status, $result->exitCode, $result->stderr);
            self::assertSame('', $result->stdout);
            self::assertSame($error, $result->stderr);
        }
    }

    public function testAnUnknownSuiteExitsTwoWithoutASummary(): void
    {
        $result = $this->launch(['run', 'nosuch'], ProcessEnvironment::clean());
        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertSame("Unknown suite: nosuch. php scripts/test.php list shows the suites.\n", $result->stderr);
    }
}

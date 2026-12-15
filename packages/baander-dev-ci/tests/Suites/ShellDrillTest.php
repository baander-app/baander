<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\Configuration\Suites\SuiteFile;
use Baander\DevCi\Suites\Command;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShellDrillTest extends TestCase
{
    private string $root;
    private string $directory;
    private string $catalog;
    /** @var resource */
    private $errors;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 4);
        $this->directory = sys_get_temp_dir() . '/baander-shell-drill-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->directory);
        $this->catalog = $this->directory . '/test-suites.json';
        AtomicFile::writeJson($this->catalog, [
            'version' => 1,
            'requirements' => ['docker' => 'a Docker daemon'],
            'suites' => [
                [
                    'id' => 'fixture-drill',
                    'kind' => 'shell',
                    'summary' => 'A fixture drill',
                    'script' => 'packages/baander-dev-ci/tests/Suites/Fixtures/drill.sh',
                    'switches' => ['BAANDER_TEST_VIDEO_SCENARIO' => ['adaptive', 'sparse-seek']],
                    'budget' => null,
                    'artifacts' => null,
                ],
                [
                    'id' => 'fixture-missing',
                    'kind' => 'shell',
                    'summary' => 'A drill whose script is gone',
                    'script' => 'packages/baander-dev-ci/tests/Suites/Fixtures/missing.sh',
                    'budget' => null,
                    'artifacts' => null,
                ],
                [
                    'id' => 'fixture-sparse',
                    'kind' => 'preset',
                    'summary' => 'The fixture drill on a sparse scenario',
                    'base' => 'fixture-drill',
                    'environment' => ['BAANDER_TEST_VIDEO_SCENARIO' => 'sparse-seek'],
                ],
            ],
        ]);
        $this->errors = fopen('php://memory', 'w+') ?: self::fail('Cannot open the error stream.');
        putenv('DRILL_RECORD=' . $this->directory . '/record');
    }

    protected function tearDown(): void
    {
        putenv('DRILL_RECORD');
        Collector::remove($this->directory);
    }

    /** @param list<string> $arguments */
    private function command(array $arguments): int
    {
        return new Command($this->root, [], getenv(), $this->catalog, errors: $this->errors)->main($arguments);
    }

    /** @return list<string> the drill's starting directory, root, scenario and arguments */
    private function record(): array
    {
        return file($this->directory . '/record', FILE_IGNORE_NEW_LINES) ?: [];
    }

    private function errors(): string
    {
        rewind($this->errors);
        return (string) stream_get_contents($this->errors);
    }

    public function testTheDrillsExitStatusIsTheCommands(): void
    {
        self::assertSame(3, $this->command(['run', 'fixture-drill', 'exit', '3']));
        self::assertSame('exit 3', $this->record()[3]);
        self::assertMatchesRegularExpression('/^scripts\/test\.php run fixture-drill: failed \(exit 3\) in [0-9.]+ s\n$/D', $this->errors());
    }

    public function testTheDrillStartsInTheCallersDirectoryAndTakesTheRootFromTheCommand(): void
    {
        $previous = (string) getcwd();
        chdir($this->directory);
        try {
            self::assertSame(0, $this->command(['run', 'fixture-drill', 'exit', '0']));
        } finally {
            chdir($previous);
        }
        self::assertSame([$this->directory, $this->root, 'adaptive'], array_slice($this->record(), 0, 3));
    }

    public function testAMissingScriptExitsSeventy(): void
    {
        self::assertSame(Command::FAILURE, $this->command(['run', 'fixture-missing']));
        self::assertStringStartsWith(
            "Cannot start fixture-missing: packages/baander-dev-ci/tests/Suites/Fixtures/missing.sh does not exist.
"
            . 'scripts/test.php run fixture-missing: failed (exit 70)',
            $this->errors(),
        );
    }

    public function testAPresetsScenarioReachesTheDrillOnlyForItsRun(): void
    {
        self::assertSame(0, $this->command(['run', 'fixture-sparse', 'exit', '0']));
        self::assertSame('sparse-seek', $this->record()[2]);
        self::assertFalse(getenv('BAANDER_TEST_VIDEO_SCENARIO'));
        self::assertSame(0, $this->command(['run', 'fixture-drill', 'exit', '0']));
        self::assertSame('adaptive', $this->record()[2]);
    }

    /**
     * Starts the command on the fixture drill in a process of its own, sends the signal once the
     * drill is ready and returns the command's result.
     *
     * @param array<string,string> $environment
     */
    private function interrupt(string $mode, int $signal, array $environment = []): ProcessResult
    {
        $executor = new EngineExecutor(ExecutionContext::bounded(120, getenv()));
        try {
            $process = $executor->start(new ProcessSpec(
                [PHP_BINARY, __DIR__ . '/Fixtures/command.php', $this->catalog, 'run', 'fixture-drill', $mode],
                environment: $environment,
                processGroup: true,
                terminationGrace: 30,
            ));
            $deadline = hrtime(true) + 30_000_000_000;
            while (!is_file($this->directory . '/record.ready') && hrtime(true) < $deadline) {
                usleep(20_000);
            }
            self::assertFileExists($this->directory . '/record.ready');
            return $executor->stop($process, $signal);
        } finally {
            $executor->close();
        }
    }

    public function testATerminatedRunLetsTheDrillsTrapFinishAndKeepsItsStatus(): void
    {
        $result = $this->interrupt('wait', 15);
        self::assertSame(143, $result->exitCode, $result->stderr);
        self::assertSame('trapped cleaned', file_get_contents($this->directory . '/record.trap'));
        self::assertMatchesRegularExpression('/(?:^|\n)scripts\/test\.php run fixture-drill: failed \(exit 143\) in [0-9.]+ s\n$/D', $result->stderr);
    }

    /** @return iterable<string,array{int,int}> */
    public static function signals(): iterable
    {
        yield 'SIGINT' => [2, 130];
        yield 'SIGTERM' => [15, 143];
    }

    #[DataProvider('signals')]
    public function testASignalDuringALongBoundedStepRunsTheCleanupWithinTheGrace(int $signal, int $status): void
    {
        $result = $this->interrupt('step', $signal, ['BAANDER_CLEANUP_TIMEOUT' => '5']);
        self::assertSame($status, $result->exitCode, $result->stderr);
        self::assertSame('trapped cleaned', @file_get_contents($this->directory . '/record.trap'), 'The cleanup ran before the group was killed.');
        self::assertMatchesRegularExpression('/(?:^|\n)scripts\/test\.php run fixture-drill: failed \(exit ' . $status . '\) in [0-9.]+ s\n$/D', $result->stderr);
    }

    public function testADrillWhoseTrapExitsZeroAfterASignalStillFails(): void
    {
        $result = $this->interrupt('zero', 2);
        self::assertSame(130, $result->exitCode, $result->stderr);
        self::assertMatchesRegularExpression('/(?:^|\n)scripts\/test\.php run fixture-drill: failed \(exit 130\) in [0-9.]+ s\n$/D', $result->stderr);
    }

    public function testEveryCatalogShellDrillIsABashScriptThatTakesItsRootFromTheCommand(): void
    {
        $drills = array_filter(SuiteFile::load()->entries, static fn(array $entry): bool => $entry['kind'] === 'shell');
        self::assertNotSame([], $drills);
        $executor = new EngineExecutor(ExecutionContext::bounded(60, getenv()));
        try {
            foreach ($drills as $id => $entry) {
                $script = $this->root . '/' . $entry['script'];
                self::assertFileExists($script, $id);
                self::assertSame(0, $executor->run(new ProcessSpec(['bash', '-n', $script]), new CompletionPolicy(null))->exitCode, $id);
                $source = (string) file_get_contents($script);
                self::assertStringContainsString('${BAANDER_ROOT:?', $source, $id);
                self::assertStringNotContainsString('dirname', $source, $id);
            }
        } finally {
            $executor->close();
        }
    }
}

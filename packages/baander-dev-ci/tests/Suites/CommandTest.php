<?php

declare(strict_types=1);

namespace Baander\DevCi\Tests\Suites;

use Baander\DevCi\Suites\Command;
use Baander\Filesystem\PrivateDirectory;
use Baander\Images\Inventory\Collector;
use Baander\Process\Execution\SignalScope;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Swoole\Process;

final class CommandTest extends TestCase
{
    private string $directory;
    /** @var list<array{string,list<string>}> */
    private array $calls = [];
    /** @var resource */
    private $output;
    /** @var resource */
    private $errors;
    private string $precision;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-suite-command-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->directory);
        $this->writeCatalog([
            self::entry('backend', 'suite', 'backend', [
                'summary' => 'Backend PHPUnit suites',
                'images' => ['application', 'postgres'],
                'budgetOverrides' => ['BAANDER_TEST_TIMEOUT'],
                'requirements' => ['docker'],
                'artifacts' => 'var/test-runs/<run>/',
                'ci' => ['backend-shard'],
            ]),
            ['id' => 'unit', 'kind' => 'preset', 'summary' => 'Unit and static analysis rules', 'base' => 'backend', 'arguments' => ['--testsuite', 'Unit'], 'budget' => 40],
            self::entry('failing', 'suite', 'failing', ['budget' => null]),
            self::entry('usage', 'suite', 'usage'),
            self::entry('crashing', 'suite', 'crashing'),
            self::entry('chain', 'suite', 'chain'),
            self::entry('signalled', 'suite', 'signalled'),
            ['id' => 'two-command-browser', 'kind' => 'hook', 'summary' => 'The browser hook fixture', 'driver' => 'hook', 'php' => ['precision' => '7']],
            ['id' => 'operator-child', 'kind' => 'child', 'summary' => 'The operator child fixture', 'driver' => 'child'],
        ]);
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        $this->output = $output;
        $this->errors = $errors;
        $this->precision = ini_get('precision');
    }

    protected function tearDown(): void
    {
        ini_set('precision', $this->precision);
        Collector::remove($this->directory);
    }

    /**
     * @param array<string,mixed> $fields
     * @return array<string,mixed>
     */
    private static function entry(string $id, string $kind, string $driver, array $fields = []): array
    {
        return [
            'id' => $id,
            'kind' => $kind,
            'summary' => 'The ' . $id . ' fixture',
            'driver' => $driver,
            'budget' => 'backend',
            'artifacts' => null,
            ...$fields,
        ];
    }

    /** @param list<array<string,mixed>> $suites */
    private function writeCatalog(array $suites): void
    {
        $document = ['version' => 1, 'requirements' => ['docker' => 'a Docker daemon'], 'suites' => $suites];
        file_put_contents($this->directory . '/test-suites.json', json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    /** @return array<string,Closure(list<string>,Command):int> */
    private function drivers(): array
    {
        $record = fn(string $driver, int $status): Closure => function (array $arguments) use ($driver, $status): int {
            $this->calls[] = [$driver, $arguments];
            fwrite($this->output, $driver . " output\n");
            fwrite($this->errors, $driver . " diagnostics\n");
            return $status;
        };
        return [
            'backend' => $record('backend', 0),
            'failing' => $record('failing', 78),
            'usage' => static fn(array $arguments): int => throw new InvalidArgumentException('Unknown option: ' . ($arguments[0] ?? '')),
            'crashing' => static fn(): int => throw new RuntimeException('The fixture broke.'),
            'hook' => function (array $arguments): int {
                $this->calls[] = ['hook', [...$arguments, 'precision=' . ini_get('precision')]];
                return 3;
            },
            'child' => $record('child', 0),
            'chain' => static fn(array $arguments, Command $command): int => $command->call($arguments[0] ?? ''),
            // A driver whose own signal handling saw SIGINT and still returned 0.
            'signalled' => static function (): int {
                $signals = new SignalScope();
                try {
                    Process::kill((int) getmypid(), SIGINT);
                    $signals->dispatch();
                    return 0;
                } finally {
                    $signals->close();
                }
            },
        ];
    }

    /**
     * @param list<string> $arguments
     * @param array<string,string> $environment
     */
    private function command(array $arguments, array $environment = [], ?string $catalog = null): int
    {
        $command = new Command(
            $this->directory,
            $this->drivers(),
            $environment,
            $catalog ?? $this->directory . '/test-suites.json',
            $this->output,
            $this->errors,
        );
        return $command->main($arguments);
    }

    /** @param resource $stream */
    private static function contents($stream): string
    {
        rewind($stream);
        return (string) stream_get_contents($stream);
    }

    public function testListShowsSuitesAndPresetsWithTheirResolvedBudgetsButNoHooksOrChildren(): void
    {
        self::assertSame(0, $this->command(['list']));
        $listing = self::contents($this->output);
        foreach (['backend', 'unit', 'failing', 'usage', 'crashing'] as $id) {
            self::assertMatchesRegularExpression('/^' . $id . '$/m', $listing);
        }
        self::assertStringNotContainsString('two-command-browser', $listing);
        self::assertStringNotContainsString('operator-child', $listing);
        self::assertStringContainsString(
            "backend\n"
            . "    Backend PHPUnit suites\n"
            . "    Needs: docker\n"
            . "    Images: application, postgres\n"
            . "    Budget: 3600 s (budget backend, from the defaults; override with BAANDER_TEST_TIMEOUT)\n"
            . "    Artifacts: var/test-runs/<run>/\n"
            . "    CI jobs: backend-shard\n",
            $listing,
        );
        self::assertStringContainsString("    Budget: 40 s, fixed by the suite\n", $listing);
        self::assertStringContainsString("    Budget: none; the suite runs unbounded\n", $listing);
        self::assertStringContainsString("Host requirements:\n    docker: a Docker daemon\n", $listing);
        self::assertSame('', self::contents($this->errors));
        self::assertSame([], $this->calls);
    }

    public function testListShowsABudgetRaisedThroughTheEnvironment(): void
    {
        self::assertSame(0, $this->command(['list'], ['BAANDER_TEST_TIMEOUT' => '5400']));
        self::assertStringContainsString(
            'Budget: 5400 s (budget backend, from the environment; override with BAANDER_TEST_TIMEOUT)',
            self::contents($this->output),
        );
    }

    public function testListShowsABudgetRaisedInTheLocalToolingSettings(): void
    {
        file_put_contents($this->directory . '/dev.local.json', '{"tooling": {"budgets": {"backend": 4000}}}');
        self::assertSame(0, $this->command(['list']));
        self::assertStringContainsString('Budget: 4000 s (budget backend, from dev.local.json;', self::contents($this->output));
    }

    public function testRunPassesArgumentsUnchangedAndSummarizesOnStandardErrorAfterTheSuite(): void
    {
        $arguments = ['--flag', 'value', '--', '-x', 'tests/Unit/Path Test.php', '--help'];
        self::assertSame(0, $this->command(['run', 'backend', ...$arguments]));
        self::assertSame([['backend', $arguments]], $this->calls);
        self::assertSame("backend output\n", self::contents($this->output));
        self::assertMatchesRegularExpression(
            '/\Abackend diagnostics\nscripts\/test\.php run backend: passed \(exit 0\) in \d+\.\d s\n\z/',
            self::contents($this->errors),
        );
    }

    public function testRunReturnsTheSuitesOwnExitCode(): void
    {
        self::assertSame(78, $this->command(['run', 'failing']));
        self::assertMatchesRegularExpression('/ failed \(exit 78\) in \d+\.\d s\n\z/', self::contents($this->errors));
    }

    public function testASuiteThrowingAUsageErrorExitsTwoAndAnyOtherFailureOne(): void
    {
        self::assertSame(2, $this->command(['run', 'usage', '--bogus']));
        self::assertMatchesRegularExpression('/\AUnknown option: --bogus\nscripts\/test\.php run usage: failed \(exit 2\)/', self::contents($this->errors));
        self::assertSame(1, $this->command(['run', 'crashing']));
        self::assertStringContainsString("The fixture broke.\nscripts/test.php run crashing: failed (exit 1)", self::contents($this->errors));
    }

    public function testAnUnknownSuiteIsAUsageErrorThatNamesList(): void
    {
        self::assertSame(2, $this->command(['run', 'nosuch']));
        self::assertSame("Unknown suite: nosuch. php scripts/test.php list shows the suites.\n", self::contents($this->errors));
        self::assertSame('', self::contents($this->output));
        self::assertSame([], $this->calls);
    }

    public function testAHookRunsWithItsIniSettingsAndNoSummary(): void
    {
        self::assertSame(3, $this->command(['hook', 'two-command-browser', 'phase', '/artifacts']));
        self::assertSame([['hook', ['phase', '/artifacts', 'precision=7']]], $this->calls);
        self::assertSame('', self::contents($this->errors));
        self::assertSame(0, $this->command(['child', 'operator-child', 'cleanup']));
        self::assertSame(['child', ['cleanup']], $this->calls[1]);
        self::assertSame("child diagnostics\n", self::contents($this->errors));
    }

    public function testAChainCallToAnUnknownSuiteOrAHookIsAUsageError(): void
    {
        foreach (['nosuch', 'two-command-browser'] as $id) {
            self::assertSame(Command::USAGE, $this->command(['run', 'chain', $id]), $id);
            self::assertStringStartsWith('Unknown suite: ' . $id . ".\nscripts/test.php run chain: failed (exit 2)", self::contents($this->errors));
            ftruncate($this->errors, 0);
        }
        self::assertSame([], $this->calls);
    }

    public function testADriverThatReturnsZeroAfterASignalExitsWithTheSignalsStatus(): void
    {
        self::assertSame(130, $this->command(['run', 'signalled']));
        self::assertStringStartsWith('scripts/test.php run signalled: failed (exit 130)', self::contents($this->errors));
    }

    public function testUnknownHooksAndChildrenAreUsageErrors(): void
    {
        self::assertSame(Command::USAGE, $this->command(['hook', 'nosuch', 'phase']));
        self::assertSame(Command::USAGE, $this->command(['child', 'nosuch']));
        self::assertSame("Unknown hook: nosuch.\nUnknown child: nosuch.\n", self::contents($this->errors));
        self::assertSame('', self::contents($this->output));
        self::assertSame([], $this->calls);
    }

    public function testRunRefusesHooksAndChildrenAndHookRefusesSuites(): void
    {
        self::assertSame(2, $this->command(['run', 'two-command-browser']));
        self::assertSame(2, $this->command(['run', 'operator-child']));
        self::assertSame(2, $this->command(['hook', 'backend']));
        self::assertSame(2, $this->command(['child', 'two-command-browser']));
        self::assertSame(2, $this->command(['hook', 'nosuch']));
        self::assertSame([], $this->calls);
        self::assertSame(
            "two-command-browser is a hook; start it with php scripts/test.php hook two-command-browser.\n"
            . "operator-child is a child; start it with php scripts/test.php child operator-child.\n"
            . "backend is a suite; start it with php scripts/test.php run backend.\n"
            . "two-command-browser is a hook; start it with php scripts/test.php hook two-command-browser.\n"
            . "Unknown hook: nosuch.\n",
            self::contents($this->errors),
        );
    }

    public function testAnUnreadableOrInvalidCatalogExitsSeventy(): void
    {
        self::assertSame(Command::FAILURE, $this->command(['run', 'backend'], catalog: $this->directory . '/missing.json'));
        self::assertStringStartsWith('Cannot read the suite catalog: Cannot read configuration', self::contents($this->errors));
        $this->writeCatalog([self::entry('backend', 'suite', 'unknown-driver')]);
        self::assertSame(Command::FAILURE, $this->command(['list']));
        self::assertStringContainsString('Test suite backend: unknown driver unknown-driver.', self::contents($this->errors));
        self::assertSame([], $this->calls);
    }

    public function testHelpAndUsageErrors(): void
    {
        self::assertSame(0, $this->command(['--help']));
        self::assertStringContainsString('php scripts/test.php run SUITE [ARGUMENTS...]', self::contents($this->output));
        self::assertSame(0, $this->command(['run', '--help']));
        foreach ([[], ['launch'], ['run'], ['run', '--flag'], ['list', 'backend'], ['hook']] as $arguments) {
            self::assertSame(Command::USAGE, $this->command($arguments), implode(' ', $arguments));
        }
        self::assertSame([], $this->calls);
        self::assertSame(6, substr_count(self::contents($this->errors), 'See php scripts/test.php --help.'));
    }
}

<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\Containers\Docker\Target;
use Baander\DevEnvironment\Qualification\DevelopmentQualification;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DevelopmentQualificationTest extends TestCase
{
    private const string ROOT = '/qualified/checkout';

    private string $directory;
    private string $captured;
    /** @var list<ProcessSpec> */
    private array $commands = [];
    /** @var list<array{string,array<string,string>}> */
    private array $parts = [];
    /** @var array<string,int> */
    private array $statuses = [];
    /** @var list<string> */
    private array $targets = [];
    /** @var array<string,int> the signal that arrives while a part runs, by part */
    private array $signals = [];
    private ?int $signal = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/baander-development-qualification-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($this->directory);
        $this->captured = $this->directory . '/captured-target.json';
        AtomicFile::writeJson($this->captured, new Target('/fake/docker', 'unix:///tmp/baander.app-qualification.sock', 'qualification-daemon', null, null)->toArray());
    }

    protected function tearDown(): void
    {
        foreach ([...$this->targets, $this->captured] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        foreach ([...array_map(dirname(...), $this->targets), $this->directory] as $directory) {
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    /** @param array<string,string> $variables */
    private function qualification(array $variables = []): DevelopmentQualification
    {
        $executor = new class (function (ProcessSpec $command): void {
            $this->commands[] = $command;
        }) implements CommandExecutor {
            /** @param \Closure(ProcessSpec):void $record */
            public function __construct(private \Closure $record) {}

            public function run(ProcessSpec $command, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
            {
                ($this->record)($command);
                $output = in_array('info', $command->argv, true) ? json_encode(['ID' => 'qualification-daemon'], JSON_THROW_ON_ERROR) : '';
                return $policy->complete(new ProcessResult(0, null, false, false, $output, '', 0), $command);
            }

            public function start(ProcessSpec $command): RunningProcess
            {
                throw new LogicException('The qualification starts no background process.');
            }

            public function wait(RunningProcess $process, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
            {
                throw new LogicException('The qualification starts no background process.');
            }

            public function stop(RunningProcess $process, int $signal = 15): ProcessResult
            {
                throw new LogicException('The qualification starts no background process.');
            }
        };
        $part = fn(string $name): \Closure => function (array $environment) use ($name): int {
            $this->parts[] = [$name, $environment];
            $this->targets[] = $environment['BAANDER_TOOLING_TARGET_FILE'];
            $this->signal ??= $this->signals[$name] ?? null;
            return $this->statuses[$name] ?? 0;
        };
        return new DevelopmentQualification(
            self::ROOT,
            [
                'BAANDER_TOOLING_TARGET_FILE' => $this->captured,
                'BAANDER_TEST_IMAGE' => 'baander.app/ci:qualification',
                'BAANDER_TEST_POSTGRES_IMAGE' => 'baander.app/postgres:qualification',
                ...$variables,
            ],
            ToolingConfiguration::resolve(),
            $executor,
            $part('database'),
            $part('worker-source'),
            fn(): ?int => $this->signal,
        );
    }

    /** @return list<string> the commands other than the Docker identity check */
    private function started(): array
    {
        return $this->commands
            |> (static fn(array $commands): array => array_filter($commands, static fn(ProcessSpec $command): bool => !in_array('info', $command->argv, true)))
            |> (static fn(array $commands): array => array_map(static fn(ProcessSpec $command): string => implode(' ', $command->argv), $commands))
            |> array_values(...);
    }

    public function testComponentsOnlyRunsTheDatabaseAndWorkerSourcePartsOnOneResolvedTarget(): void
    {
        $this->expectOutputString("PASS: component safety and source admission. Integrated host acceptance was not selected.\n");
        self::assertSame(0, $this->qualification()->run([DevelopmentQualification::COMPONENTS_ONLY]));
        self::assertSame(['database', 'worker-source'], array_column($this->parts, 0));
        [[, $database], [, $workerSource]] = $this->parts;
        $target = $database['BAANDER_TOOLING_TARGET_FILE'];
        self::assertSame(['BAANDER_TOOLING_TARGET_FILE' => $target, 'BAANDER_DATABASE_TEST_IMAGE' => 'baander.app/postgres:qualification'], $database);
        self::assertSame(['BAANDER_TOOLING_TARGET_FILE' => $target], $workerSource);
        self::assertNotSame($this->captured, $target);
        self::assertSame(AtomicFile::readJson($this->captured), AtomicFile::readJson($target));
        self::assertSame([], $this->started());
    }

    public function testAFailingPartStopsTheChainWithItsStatus(): void
    {
        $this->statuses = ['database' => 5];
        $this->expectOutputString('');
        self::assertSame(5, $this->qualification()->run([DevelopmentQualification::COMPONENTS_ONLY]));
        self::assertSame(['database'], array_column($this->parts, 0));

        $this->parts = [];
        $this->statuses = ['worker-source' => 3];
        self::assertSame(3, $this->qualification([
            'BAANDER_QUALIFICATION_WORKSPACE' => '/disposable/workspace',
            'BAANDER_QUALIFICATION_STATE_ROOT' => '/disposable/state',
        ])->run([]));
        self::assertSame(['database', 'worker-source'], array_column($this->parts, 0));
        self::assertSame([], $this->started());
    }

    public function testASignalDuringAPartThatStillPassesStopsTheChainWithTheSignalsStatus(): void
    {
        $this->signals = ['database' => 2];
        $this->expectOutputString('');
        self::assertSame(130, $this->qualification()->run([DevelopmentQualification::COMPONENTS_ONLY]));
        self::assertSame(['database'], array_column($this->parts, 0));

        $this->parts = [];
        $this->signal = null;
        $this->signals = ['worker-source' => 15];
        self::assertSame(143, $this->qualification([
            'BAANDER_QUALIFICATION_WORKSPACE' => '/disposable/workspace',
            'BAANDER_QUALIFICATION_STATE_ROOT' => '/disposable/state',
        ])->run([]));
        self::assertSame(['database', 'worker-source'], array_column($this->parts, 0));
        self::assertSame([], $this->started());
    }

    public function testTheFullChainEndsWithTheAcceptanceOnTheDisposablePaths(): void
    {
        $this->expectOutputString("PASS: component safety, source admission and integrated disposable workflow acceptance.\n");
        self::assertSame(0, $this->qualification([
            'BAANDER_QUALIFICATION_WORKSPACE' => '/disposable/workspace',
            'BAANDER_QUALIFICATION_STATE_ROOT' => '/disposable/state',
            'BAANDER_QUALIFICATION_HOST_STATE_ROOT' => '/disposable/host-state',
            'BAANDER_QUALIFICATION_BROWSER_CHECK' => '/disposable/browser-check.mjs',
        ])->run([]));
        self::assertSame(['database', 'worker-source'], array_column($this->parts, 0));
        self::assertSame(
            [PHP_BINARY . ' scripts/dev_environment_acceptance.php --workspace /disposable/workspace --state-root /disposable/state'
                . ' --host-state-root /disposable/host-state --browser-check /disposable/browser-check.mjs'],
            $this->started(),
        );
        $acceptance = end($this->commands);
        self::assertNotFalse($acceptance);
        self::assertSame(self::ROOT, $acceptance->cwd);
        self::assertSame(['BAANDER_TOOLING_TARGET_FILE' => $this->parts[0][1]['BAANDER_TOOLING_TARGET_FILE']], $acceptance->environment);
    }

    public function testUnknownOptionsAndMissingInputsStopBeforeAnyPart(): void
    {
        foreach ([['--bogus'], [DevelopmentQualification::COMPONENTS_ONLY, 'extra']] as $arguments) {
            try {
                $this->qualification()->run($arguments);
                self::fail('The qualification accepted ' . implode(' ', $arguments));
            } catch (InvalidArgumentException $error) {
                self::assertSame('Unknown option: ' . $arguments[0], $error->getMessage());
                self::assertSame(2, $error->getCode());
            }
        }
        $missing = [
            [['BAANDER_TEST_POSTGRES_IMAGE' => ''], [DevelopmentQualification::COMPONENTS_ONLY], 'BAANDER_TEST_POSTGRES_IMAGE: Select an already built disposable qualification image.'],
            [['BAANDER_QUALIFICATION_WORKSPACE' => '/disposable/workspace'], [], 'BAANDER_QUALIFICATION_STATE_ROOT: Select a new disposable qualification path.'],
        ];
        foreach ($missing as [$variables, $arguments, $message]) {
            try {
                $this->qualification($variables)->run($arguments);
                self::fail('The qualification started without ' . $message);
            } catch (RuntimeException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        self::assertSame([], $this->parts);
        self::assertSame([], $this->commands);
    }
}

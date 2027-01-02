<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests;

use Baander\Configuration\ToolingConfiguration;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\Containers\Docker\Target;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessRunner;
use Baander\Process\Execution\ProcessSpec;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;
use PHPUnit\Framework\TestCase;

final class DevelopmentCliBoundaryTest extends TestCase
{
    private string $root;
    private string $repository;
    private InstanceStateStore $store;
    private string $entrypoint;
    private const string ID = 'preview-0123456789abcdef';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-cli-boundary-' . bin2hex(random_bytes(8));
        $this->repository = $this->root . '/repository';
        PrivateDirectory::prepare($this->repository);
        PrivateDirectory::prepare($this->root . '/bin');
        $this->store = new InstanceStateStore($this->root . '/state');
        $this->entrypoint = dirname(__DIR__, 3) . '/scripts/dev-environment.php';
        $this->executable('git', ['repository' => $this->repository]);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @param array<string,mixed> $configuration */
    private function executable(string $name, array $configuration): string
    {
        $configurationFile = $this->root . '/' . $name . '.json';
        AtomicFile::writeJson($configurationFile, $configuration);
        $path = $this->root . '/bin/' . $name;
        file_put_contents($path, '#!' . PHP_BINARY . "\n<?php\n\$_SERVER['argv'] = [\$_SERVER['argv'][0], " . var_export($configurationFile, true) . ", ...array_slice(\$_SERVER['argv'], 1)]"
            . ";\nrequire " . var_export(dirname(__DIR__, 3) . '/packages/baander-dev-environment/tests/Fixtures/development-cli-git.php', true) . ";\n");
        chmod($path, 0700);
        return $path;
    }

    /** @return array<string,string> */
    private function environment(string $budget): array
    {
        return array_replace(ProcessEnvironment::clean(), ['PATH' => $this->root . '/bin:' . (getenv('PATH') ?: '/usr/bin:/bin'),
            'BAANDER_TEST_TIMEOUT' => $budget]);
    }

    /** @return list<string> */
    private function arguments(string $command, string $instance = self::ID): array
    {
        $option = ['status' => '--json', 'update' => '--automatic'][$command] ?? null;
        return [PHP_BINARY, $this->entrypoint, '--state-root', $this->store->root, $command, '--instance', $instance,
            ...($option === null ? [] : [$option])];
    }

    private function runCli(string $command, string $budget = '10', string $instance = self::ID, float $timeout = 5): ProcessResult
    {
        return new ProcessRunner()->run(new ProcessSpec(
            $this->arguments($command, $instance),
            cwd: $this->repository,
            environment: $this->environment($budget),
            timeout: $timeout,
            processGroup: true,
        ));
    }

    /** @return array<string,mixed> */
    private function savedInstance(int $version = 1): array
    {
        $docker = $this->executable('docker', ['mode' => 'docker', 'calls' => $this->root . '/docker-calls.jsonl']);
        $instance = ['version' => $version, 'id' => self::ID, 'kind' => 'preview', 'project' => 'cli-boundary',
            'hostname' => 'boundary.baander.test', 'phase' => 'stopped', 'worktree' => $this->repository,
            'repository' => 'https://forgejo.baander.app/baander/baander.git',
            'compose_file' => $this->root . '/saved-compose.json',
            'docker' => new Target($docker, 'unix:///tmp/baander.app-cli-boundary.sock', 'boundary-daemon', null, null)->toArray(),
            'media' => [['source' => $this->root . '/missing-media', 'target' => '/media/movies']],
            'libraries' => [['slug' => 'movies', 'name' => 'Movies', 'type' => 'movies',
                'source' => $this->root . '/missing-media', 'target' => '/media/movies']]];
        AtomicFile::write($this->repository . '/dev.local.json', '{invalid current configuration');
        AtomicFile::writeJson($instance['compose_file'], ['services' => []]);
        AtomicFile::writeJson($this->store->directory(self::ID) . '/state.json', $instance);
        return $instance;
    }

    public function testCliDeadlineRemainsTimeoutWhenTerminatedChildExitsZero(): void
    {
        $marker = $this->root . '/git-started';
        $this->executable('git', ['repository' => $this->repository, 'hang' => true, 'marker' => $marker]);
        $result = $this->runCli('status', '0.4');
        self::assertFalse($result->timedOut, 'Outer supervision timed out instead of the CLI budget.');
        self::assertSame(124, $result->exitCode, $result->stderr);
        self::assertSame('0', file_get_contents($marker . '.stopped'));
        self::assertDirectoryDoesNotExist($this->store->root);
    }

    public function testCliStatusDoesNotSwallowTimeoutDuringSnapshotInspection(): void
    {
        $this->savedInstance();
        $marker = $this->root . '/snapshot-started';
        $this->executable('git', ['repository' => $this->repository, 'hang-snapshot' => true, 'marker' => $marker]);
        $result = $this->runCli('status', '4');
        self::assertSame(124, $result->exitCode, $result->stderr);
        self::assertFileExists($marker);
        self::assertSame('0', file_get_contents($marker . '.stopped'));
    }

    public function testOrdinaryCommandUsesResolvedLocalWorkflowBudget(): void
    {
        $instance = $this->savedInstance();
        $instance['phase'] = 'ready';
        AtomicFile::writeJson($this->store->directory(self::ID) . '/state.json', $instance);
        AtomicFile::writeJson($this->repository . '/dev.local.json', ['tooling' => ['budgets' => ['backend' => 2.5]]]);
        $marker = $this->root . '/compose-started';
        $this->executable('docker', ['mode' => 'docker', 'calls' => $this->root . '/docker-calls.jsonl', 'hang-command' => true, 'marker' => $marker]);
        $environment = $this->environment('10');
        unset($environment['BAANDER_TEST_TIMEOUT']);
        $result = new ProcessRunner()->run(new ProcessSpec(
            [...$this->arguments('exec'), '--', 'php', 'bin/console', '--version'],
            cwd: $this->repository,
            environment: $environment,
            timeout: 8,
            processGroup: true,
        ));
        self::assertSame(124, $result->exitCode, $result->stderr);
        self::assertFileExists($marker);
        self::assertSame('0', file_get_contents($marker . '.stopped'));
    }

    public function testCliCancellationRemainsSignalStatusWhenChildExitsZero(): void
    {
        $marker = $this->root . '/git-started';
        $this->executable('git', ['repository' => $this->repository, 'hang' => true, 'marker' => $marker]);
        $process = proc_open(
            ['env', '--default-signal=INT,TERM', '--', ...$this->arguments('status')],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repository,
            $this->environment('10'),
        );
        self::assertIsResource($process);
        try {
            fclose($pipes[0]);
            $deadline = hrtime(true) / 1_000_000_000 + 5;
            while (!is_file($marker) && hrtime(true) / 1_000_000_000 < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($marker);
            self::assertTrue(proc_terminate($process, SIGTERM));
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                if (hrtime(true) / 1_000_000_000 >= $deadline) {
                    self::fail('CLI cancellation did not finish within supervision budget.');
                }
                usleep(10000);
            } while (true);
            self::assertSame(143, $status['exitcode'], stream_get_contents($pipes[2]));
            self::assertSame('0', file_get_contents($marker . '.stopped'));
            self::assertDirectoryDoesNotExist($this->store->root);
        } finally {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, SIGKILL);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }
    }

    public function testStatusIgnoresInvalidCurrentConfigurationAndMissingMedia(): void
    {
        $this->savedInstance();
        $result = $this->runCli('status');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('stopped', json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR)['phase']);
        self::assertFileDoesNotExist($this->root . '/docker-calls.jsonl');
    }

    /** The automatic update runs as a service, so its journal and the status are all that a person sees of a try. */
    public function testAnAutomaticRecoveryShowsInTheJournalAndInTheStatus(): void
    {
        $instance = array_replace($this->savedInstance(), [
            'id' => 'persistent', 'kind' => 'persistent', 'phase' => 'blocked', 'media' => [], 'libraries' => [],
            'initialization' => 'complete', 'database_mutation_started' => false,
            'tooling' => ToolingConfiguration::resolve()->toArray(),
        ]);
        // No release was running, and the Docker of this test starts none.
        $instance['prepared_release'] = DevelopmentCommandExecutor::release(['revision' => 'interrupted-release'], $instance);
        AtomicFile::writeJson($this->store->directory('persistent') . '/state.json', $instance);
        $this->store->setEnabled('persistent', true);

        $update = $this->runCli('update', '60', 'persistent', timeout: 60);
        self::assertNotSame(0, $update->exitCode, $update->stderr);
        self::assertStringContainsString('Automatic recovery 1 of 4 for release interrupted-release starts', $update->stderr);
        self::assertStringContainsString('Automatic recovery 1 of 4 for release interrupted-release failed; the next one follows after', $update->stderr);

        $repair = ['found_at' => date(DATE_ATOM), 'missing' => ['workers' => 'control: it ended'], 'scope' => 'only what was missing', 'repeated' => 1, 'ended_at' => date(DATE_ATOM), 'result' => 'started'];
        $this->store->save('persistent', [...$this->store->load('persistent') ?? [], 'last_repair' => $repair]);
        $controller = str_repeat('a', 32);
        AtomicFile::writeJson($this->store->root . '/controller/selected.json', ['generation' => $controller, 'former' => null]);
        AtomicFile::write($this->store->root . '/controller/generations/' . $controller . '/revision', 'served-release');
        $status = $this->runCli('status', '60', 'persistent', timeout: 60);
        self::assertSame(0, $status->exitCode, $status->stderr);
        $shown = json_decode($status->stdout, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('served-release', $shown['updater_revision']);
        self::assertEquals($repair, $shown['last_repair']);
        self::assertSame('Cannot verify owned Docker network inventory.', $shown['failure_cause']);
        $recovery = $shown['automatic_recovery'];
        self::assertSame(['interrupted-release', 1, 4], [$recovery['revision'], $recovery['attempts'], $recovery['limit']]);
        self::assertGreaterThan(time(), strtotime($recovery['next_at']));
    }

    /** A release's code has no time limit, so a person has to find the one that hangs. */
    public function testTheStatusNamesTheProcessThatHoldsTheInstance(): void
    {
        $this->savedInstance();
        $shown = function (): ?array {
            $result = $this->runCli('status');
            self::assertSame(0, $result->exitCode, $result->stderr);

            return json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR)['operation'];
        };
        self::assertNull($shown());
        $lock = $this->store->lock(self::ID);
        try {
            self::assertSame(['process' => getmypid()], $shown());
            $accepted = ['process' => 4711, 'at' => date(DATE_ATOM)];
            $this->store->save(self::ID, [...$this->store->load(self::ID) ?? [], 'handover' => ['id' => 'given', 'step' => 'start', 'revision' => 'new', 'source' => '/source', 'accepted' => $accepted]]);
            self::assertEquals(['process' => 4711, 'since' => $accepted['at'], 'step' => 'start', 'revision' => 'new'], $shown());
        } finally {
            $lock->release();
        }
        self::assertNull($shown());
    }

    public function testFutureSchemaRemainsAvailableToRawCliStatus(): void
    {
        $this->savedInstance(version: 99);
        $result = $this->runCli('status');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame(self::ID, json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR)['id']);
    }

    public function testDownUsesSavedOwnershipDespiteInvalidConfigurationAndMissingMedia(): void
    {
        $this->savedInstance();
        $result = $this->runCli('down');
        self::assertSame(0, $result->exitCode, $result->stderr);
        self::assertSame('stopped', $this->store->load(self::ID)['phase']);
        $commands = array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->root . '/docker-calls.jsonl', FILE_IGNORE_NEW_LINES),
        );
        self::assertTrue(array_any($commands, static fn(array $arguments): bool => in_array('down', $arguments, true)));
        self::assertFalse(array_any($commands, static fn(array $arguments): bool => in_array('pull', $arguments, true) || in_array('build', $arguments, true)));
    }

    /** A down ignores a cancellation once it stops things; while it waits for its turn it has not begun. */
    public function testADownThatWaitsForAnotherOperationCanBeInterrupted(): void
    {
        $this->savedInstance();
        $lock = $this->store->lock(self::ID);
        $executor = new EngineExecutor(ExecutionContext::bounded(60, $this->environment('60')));
        $log = $this->root . '/down.log';
        try {
            $down = $executor->start(new ProcessSpec($this->arguments('down'), cwd: $this->repository, logPath: $log, processGroup: true, terminationGrace: 20));
            while (!str_contains((string) @file_get_contents($log), 'Waiting for another operation on this instance to end: its phase is stopped.')) {
                self::assertNull($down->result(), (string) @file_get_contents($log));
                $executor->pump();
                usleep(1000);
            }
            $result = $executor->stop($down, 2);
        } finally {
            $lock->release();
            $executor->close();
        }
        self::assertSame(130, $result->exitCode, (string) file_get_contents($log));
        self::assertFileDoesNotExist($this->root . '/docker-calls.jsonl');
    }

    public function testRemoveRefusesAnInstanceWhoseSavedProjectIsNotItsOwnBeforeAnyDockerCall(): void
    {
        $this->savedInstance();
        $result = $this->runCli('remove');
        self::assertNotSame(0, $result->exitCode);
        self::assertStringContainsString('Saved Compose project does not belong to this instance; nothing was removed.', $result->stderr . $result->stdout);
        self::assertSame(self::ID, $this->store->load(self::ID)['id']);
        self::assertFileDoesNotExist($this->root . '/docker-calls.jsonl');
    }

    public function testResetNeedsAnExplicitConfirmationBeforeAnyDockerCall(): void
    {
        $this->savedInstance();
        $saved = $this->store->load(self::ID);
        $result = $this->runCli('reset');
        self::assertNotSame(0, $result->exitCode);
        self::assertStringContainsString('Add --delete-data to confirm it.', $result->stderr . $result->stdout);
        self::assertSame($saved, $this->store->load(self::ID));
        self::assertFileDoesNotExist($this->root . '/docker-calls.jsonl');
    }
}

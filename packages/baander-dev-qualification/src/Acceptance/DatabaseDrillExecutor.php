<?php

declare(strict_types=1);

namespace Baander\DevQualification\Acceptance;

use Baander\Containers\Docker\Client;
use Baander\Filesystem\AtomicFile;
use Baander\Filesystem\PrivateDirectory;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CommandFailure;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use WeakMap;

/**
 * The database drill's executor: it redacts the instance's secrets from a failed command's
 * diagnostics and checks, after each rehearsal application container, that the restored database
 * carries every migration of the checkout.
 */
final class DatabaseDrillExecutor implements CommandExecutor
{
    /** @var list<string> */
    public array $privateValues = [];
    /** @var list<string> */
    public array $expectedVersions = [];
    /** @var list<list<string>> */
    public array $rehearsalVersions = [];
    public Client $docker;

    /** @var WeakMap<RunningProcess,ProcessSpec> */
    private WeakMap $commands;

    public function __construct(private readonly CommandExecutor $executor)
    {
        $this->commands = new WeakMap();
    }

    public function run(ProcessSpec $command, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
    {
        try {
            $result = $this->executor->run($command, $policy);
        } catch (CommandFailure $error) {
            $this->failure($error);
        }
        return $this->observe($command, $result);
    }

    public function start(ProcessSpec $command): RunningProcess
    {
        try {
            $process = $this->executor->start($command);
        } catch (CommandFailure $error) {
            $this->failure($error);
        }
        $this->commands[$process] = $command;
        return $process;
    }

    public function wait(RunningProcess $process, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
    {
        try {
            $result = $this->executor->wait($process, $policy);
            return $this->observe($this->commands[$process], $result);
        } catch (CommandFailure $error) {
            $this->failure($error);
        } finally {
            unset($this->commands[$process]);
        }
    }

    public function stop(RunningProcess $process, int $signal = 15): ProcessResult
    {
        try {
            return $this->executor->stop($process, $signal);
        } catch (CommandFailure $error) {
            $this->failure($error);
        } finally {
            unset($this->commands[$process]);
        }
    }

    private function redact(string $value): string
    {
        foreach ($this->privateValues as $secret) {
            if ($secret !== '') {
                $value = str_replace($secret, '[redacted]', $value);
            }
        }
        return $value;
    }

    private function failure(CommandFailure $error): never
    {
        $result = $error->result;
        $sanitized = $result === null ? null : new ProcessResult(
            $result->exitCode,
            $result->signal,
            $result->timedOut,
            $result->cancelled,
            $this->redact($result->stdout),
            $this->redact($result->stderr),
            $result->duration,
            $result->requestedSignal,
        );
        $diagnostics = sys_get_temp_dir() . '/baander-dev-database-failure-' . bin2hex(random_bytes(8));
        PrivateDirectory::prepare($diagnostics);
        $log = $diagnostics . '/failure.log';
        $failureTail = substr($error->getMessage() . "\n" . ($result->stdout ?? '') . "\n" . ($result->stderr ?? ''), -20000);
        AtomicFile::write($log, $this->redact($failureTail));
        throw new CommandFailure('Disposable database drill command failed; sanitized diagnostic: ' . $log, $error->getCode(), $sanitized);
    }

    private function observe(ProcessSpec $command, ProcessResult $result): ProcessResult
    {
        $arguments = $command->argv;
        if ($result->exitCode === 0 && in_array('start', $arguments, true) && in_array('--attach', $arguments, true)) {
            $candidate = $arguments[array_key_last($arguments)];
            if (str_starts_with($candidate, 'baander-rehearsal-') && str_contains($candidate, '-app-')) {
                $restored = substr($candidate, 0, (int) strrpos($candidate, '-app-'));
                $versions = DatabaseDrill::lines(DatabaseDrill::sql($this->docker, $restored, 'SELECT version FROM doctrine_migration_versions ORDER BY version'));
                DatabaseDrill::check($versions === $this->expectedVersions, 'target migration was not applied in the isolated rehearsal');
                $this->rehearsalVersions[] = $versions;
            }
        }
        return $result;
    }
}

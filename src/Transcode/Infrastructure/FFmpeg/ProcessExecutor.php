<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

use App\Shared\Infrastructure\Swoole\Async;
use App\Shared\Infrastructure\Worker\LibraryInputs;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Shared\Infrastructure\Worker\NativeExecutionProtocol;
use App\Shared\Infrastructure\Worker\NativeMediaCommand;
use App\Shared\Infrastructure\Worker\OutputTail;
use RuntimeException;

/** Executes media work remotely in admitted workers and locally in standalone tools. */
final class ProcessExecutor
{
    /** Standard output past this many bytes fails a local command: callers parse it whole. */
    public const int OUTPUT_BYTES = NativeExecutionProtocol::OUTPUT_BYTES;

    /** Standard error keeps its newest bytes only: callers report its end. */
    public const int ERROR_TAIL_BYTES = NativeExecutionProtocol::ERROR_TAIL_BYTES;

    /** The error text of a command the native daemon ended at its run time limit. */
    private const string DEADLINE_EXCEEDED = 'Native execution deadline exceeded.';

    private static ?NativeExecutionClientInterface $nativeExecution = null;
    private static bool $nativeRequired = false;

    public static function configureNativeExecution(?NativeExecutionClientInterface $client): void
    {
        self::$nativeExecution = $client;
    }

    public static function requireNativeExecution(): void
    {
        self::$nativeRequired = true;
    }

    public static function usesNativeExecution(): bool
    {
        return self::$nativeRequired || self::$nativeExecution !== null;
    }

    /**
     * Execute a command and return stdout, stderr, and exit code. A program for documents is admitted here as
     * the native daemon admits it, and always runs in the environment that the daemon gives a command.
     *
     * @param string|list<string> $command
     * @param null|callable(): bool $continue
     * @param array<string, string>|null $localEnvironment replaces the inherited environment for local commands
     * @return array{code: int, output: string, error: string}
     */
    public static function exec(string|array $command, int $timeoutSeconds = 300, ?callable $continue = null, ?array $localEnvironment = null): array
    {
        if (self::$nativeExecution !== null) {
            if (!is_array($command)) {
                throw new RuntimeException('Remote media execution requires an argument array.');
            }
            return self::execNative($command, $timeoutSeconds, $continue);
        }
        if (self::$nativeRequired) {
            throw new RuntimeException('The worker native execution client is unavailable.');
        }
        return self::execWithProcOpen($command, $timeoutSeconds, $continue, $localEnvironment);
    }

    /** Whether a failed command's error text says that the native daemon ended it at its run time limit. */
    public static function reachedDeadline(string $error): bool
    {
        return str_contains($error, self::DEADLINE_EXCEEDED);
    }

    /**
     * @param list<string> $command
     * @param null|callable(): bool $continue
     * @return array{code: int, output: string, error: string}
     */
    public static function execNative(array $command, int $timeoutSeconds, ?callable $continue): array
    {
        $client = self::$nativeExecution ?? throw new NativeExecutionException('Native execution is unavailable.', uncertain: false);
        $handle = $client->submit($command, $timeoutSeconds);
        $terminal = false;
        try {
            while (true) {
                if ($continue !== null && !$continue()) {
                    return ['code' => -1, 'output' => '', 'error' => 'Media execution stopped.'];
                }
                $status = $client->inspect($handle);
                if (($status['state'] ?? '') === 'exited') {
                    $terminal = true;
                    return [
                        'code' => (int) ($status['exitCode'] ?? -1),
                        'output' => (string) ($status['stdout'] ?? ''),
                        'error' => self::errorText((string) ($status['stderr'] ?? ''), $status['error'] ?? null),
                    ];
                }
                if (($status['state'] ?? '') !== 'running') {
                    throw new NativeExecutionException('Native media execution state is unknown.');
                }
                Async::sleep(0.05);
            }
        } finally {
            if (!$terminal) {
                $client->signal($handle, 'stop');
                $deadline = hrtime(true) + 1_000_000_000;
                do {
                    $status = $client->inspect($handle);
                    if (($status['state'] ?? '') === 'exited') {
                        $terminal = true;
                        break;
                    }
                    if (($status['state'] ?? '') !== 'running') {
                        throw new NativeExecutionException('Native media termination state is unknown.');
                    }
                    Async::sleep(0.05);
                } while (hrtime(true) < $deadline);
                if (!$terminal) {
                    throw new NativeExecutionException('Native media execution did not confirm termination.');
                }
            }
            if (!$client->release($handle)) {
                throw new NativeExecutionException('Native media execution did not confirm release.');
            }
        }
    }

    /**
     * @param string|list<string> $command
     * @param array<string, string>|null $environment
     * @return array{code: int, output: string, error: string}
     */
    private static function execWithProcOpen(string|array $command, int $timeoutSeconds, ?callable $continue, ?array $environment): array
    {
        $readsDocument = is_array($command) && $command !== [] && NativeMediaCommand::readsDocument($command);
        if ($readsDocument) {
            $command = NativeMediaCommand::admit($command);
            $environment = NativeMediaCommand::ENVIRONMENT;
        } elseif (is_array($command) && $command !== [] && $command[0] !== NativeMediaCommand::CONFINEMENT_LAUNCHER
            && NativeMediaCommand::opensDiscInput($command)
        ) {
            throw new RuntimeException('A disc input runs only under the disc runtime confinement.');
        }
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            is_array($command) && $command !== [] ? LibraryInputs::hold($command) : $command,
            $descriptors,
            $pipes,
            env_vars: $environment,
        );

        if ($process === false) {
            throw new RuntimeException('Failed to start media process.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = new OutputTail(self::ERROR_TAIL_BYTES);
        $exitCode = null;
        $startTime = hrtime(true);
        $cancelled = false;

        try {
            while (true) {
                $status = proc_get_status($process);

                if (!$status['running']) {
                    $stdout .= stream_get_contents($pipes[1]);
                    $stderr->append((string) stream_get_contents($pipes[2]));
                    // As the native daemon reports a signal: it tells the file size limit of a program for documents from a crash.
                    $exitCode = $readsDocument && $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
                    break;
                }

                if ($continue !== null && !$continue()) {
                    proc_terminate($process, 9);
                    $cancelled = true;
                    break;
                }

                if ((hrtime(true) - $startTime) >= $timeoutSeconds * 1_000_000_000) {
                    proc_terminate($process, 9);

                    throw new LocalProcessTimeoutException(sprintf('Media process timed out after %d seconds.', $timeoutSeconds));
                }

                $read = [$pipes[1], $pipes[2]];
                $write = null;
                $except = null;
                $changed = stream_select($read, $write, $except, 0, 50_000);

                if ($changed > 0) {
                    foreach ($read as $stream) {
                        $data = fread($stream, 65536);
                        if ($data !== false && $data !== '') {
                            if ($stream === $pipes[1]) {
                                $stdout .= $data;
                            } else {
                                $stderr->append($data);
                            }
                        }
                    }
                }
                if (strlen($stdout) > self::OUTPUT_BYTES) {
                    proc_terminate($process, 9);
                    break;
                }
            }

        } finally {
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            foreach ([$pipes[1], $pipes[2]] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($process);
        }

        if ($cancelled) {
            return ['code' => -1, 'output' => '', 'error' => 'Media execution stopped.'];
        }

        // The read after the command exited can pass the bound as well.
        if (strlen($stdout) > self::OUTPUT_BYTES) {
            return ['code' => -1, 'output' => '', 'error' => self::errorText(
                $stderr->contents(),
                sprintf('Media process output exceeded %d bytes.', self::OUTPUT_BYTES),
            )];
        }

        return [
            'code' => $exitCode ?? -1,
            'output' => $stdout,
            'error' => $stderr->contents(),
        ];
    }

    /**
     * A command's error output followed by the reason it failed, when there is one. The reason
     * goes last, where callers that keep the end of the error text find it.
     */
    public static function errorText(string $stderr, ?string $reason): string
    {
        return match (true) {
            $reason === null || $reason === '' => $stderr,
            $stderr === '' => $reason,
            default => rtrim($stderr, "\n") . "\n" . $reason,
        };
    }
}

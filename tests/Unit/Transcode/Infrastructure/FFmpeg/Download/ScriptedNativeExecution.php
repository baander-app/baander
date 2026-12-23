<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\FFmpeg\Download;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use Closure;
use Symfony\Component\Process\Process;

/** Runs each command to its end as it is submitted, unless the script names an error it ends with instead. */
final class ScriptedNativeExecution implements NativeExecutionClientInterface
{
    /** @var array<string, array<string, mixed>> the finished commands' states by token */
    private array $finished = [];

    /** @param Closure(string): ?string $script the error of a command by its arguments joined by spaces, or null to run it */
    public function __construct(private readonly Closure $script)
    {
    }

    public function handshake(): array
    {
        return [];
    }

    public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
    {
        $handle = new NativeExecutionHandle(bin2hex(random_bytes(32)), 1);
        $error = ($this->script)(implode(' ', $argv));
        $process = new Process($argv, timeout: $executionTimeoutSeconds);
        $this->finished[$handle->token] = $error === null
            ? ['exitCode' => $process->run(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()]
            : ['exitCode' => -1, 'stdout' => '', 'stderr' => '', 'error' => $error];

        return $handle;
    }

    public function inspect(NativeExecutionHandle $handle): array
    {
        return ['state' => 'exited', ...$this->finished[$handle->token]];
    }

    public function signal(NativeExecutionHandle $handle, string $signal): array
    {
        return [];
    }

    public function release(NativeExecutionHandle $handle): bool
    {
        unset($this->finished[$handle->token]);

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Worker;

use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;

/**
 * A native execution peer whose first command runs until the test lets it go and whose other
 * commands fail at once. A caller that polls the held command instead of suspending lets it go
 * after a hundred inspections, so that caller fails its test instead of hanging it.
 */
final class HeldCommandPeer implements NativeExecutionClientInterface
{
    private const int POLLS_BEFORE_LETTING_GO = 100;

    /** @var list<list<string>> */
    public array $submitted = [];

    /** @var array<int, list<string>> the signals each command got, by attempt */
    public array $signals = [];

    /** @var list<int> the attempts released, in order */
    public array $released = [];

    private bool $held = true;
    private int $polls = 0;

    public function letGo(): void
    {
        $this->held = false;
    }

    public function handshake(): array
    {
        return ['ready' => true];
    }

    public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
    {
        $this->submitted[] = $argv;

        return new NativeExecutionHandle(hash('sha256', (string) count($this->submitted)), count($this->submitted));
    }

    public function inspect(NativeExecutionHandle $handle): array
    {
        $running = $handle->attempt === 1 && $this->held && !in_array('stop', $this->signals[1] ?? [], true) && ++$this->polls < self::POLLS_BEFORE_LETTING_GO;

        return $running
            ? ['state' => 'running']
            : ['state' => 'exited', 'exitCode' => 1, 'stdout' => '', 'stderr' => 'Unknown encoder', 'error' => null];
    }

    public function signal(NativeExecutionHandle $handle, string $signal): array
    {
        $this->signals[$handle->attempt][] = $signal;

        return $this->inspect($handle);
    }

    public function release(NativeExecutionHandle $handle): bool
    {
        $this->released[] = $handle->attempt;

        return true;
    }
}

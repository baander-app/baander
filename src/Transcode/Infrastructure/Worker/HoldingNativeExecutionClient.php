<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Worker;

use App\Download\Application\Port\DownloadSlotInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionClientInterface;
use App\Shared\Infrastructure\Worker\NativeExecutionHandle;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A download child's native client, which keeps the child's commands stopped while its slot holds
 * the child's work. Each submission, and each inspection of a running command, compares the hold
 * with the command's state and has the daemon stop the command's process group with SIGSTOP or
 * continue it with SIGCONT. A stopped command keeps its memory and its place, and the daemon does
 * not count the stopped time against its deadline. A command the child is stopping for good is
 * left to its SIGKILL, which ends a stopped process as well.
 */
#[Exclude]
final class HoldingNativeExecutionClient implements NativeExecutionClientInterface
{
    /** @var array<string, bool> whether the daemon keeps each command stopped, by token; a command being ended is absent */
    private array $stopped = [];

    public function __construct(
        private readonly NativeExecutionClientInterface $client,
        private readonly DownloadSlotInterface $slot,
    ) {
    }

    public function handshake(): array
    {
        return $this->client->handshake();
    }

    public function submit(array $argv, float $executionTimeoutSeconds = 600, ?int $attempt = null): NativeExecutionHandle
    {
        $handle = $this->client->submit($argv, $executionTimeoutSeconds, $attempt);
        $this->stopped[$handle->token] ??= false;
        $this->follow($handle);

        return $handle;
    }

    public function inspect(NativeExecutionHandle $handle): array
    {
        $this->follow($handle);

        return $this->client->inspect($handle);
    }

    public function signal(NativeExecutionHandle $handle, string $signal): array
    {
        if ($signal === 'stop') {
            unset($this->stopped[$handle->token]);
        }

        return $this->client->signal($handle, $signal);
    }

    public function release(NativeExecutionHandle $handle): bool
    {
        unset($this->stopped[$handle->token]);

        return $this->client->release($handle);
    }

    private function follow(NativeExecutionHandle $handle): void
    {
        $stopped = $this->stopped[$handle->token] ?? null;
        if ($stopped === null) {
            return;
        }
        $held = $this->slot->held();
        if ($held !== $stopped) {
            $this->client->signal($handle, $held ? 'pause' : 'resume');
            $this->stopped[$handle->token] = $held;
        }
    }
}

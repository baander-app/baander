<?php

declare(strict_types=1);

namespace Baander\DevEnvironment\Tests\Support;

use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\DeadlineExecutor;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Tests\Tooling\Support\DevelopmentCommandExecutor;

/** Runs commands, and remembers which of them the deadline of the update covers. */
final class DeadlineSpy extends DevelopmentCommandExecutor implements DeadlineExecutor
{
    /** @var list<ProcessSpec> */
    public array $covered = [];
    /** @var list<ProcessSpec> */
    public array $exempt = [];
    private bool $outside = false;

    public function outsideDeadline(\Closure $step): mixed
    {
        $this->outside = true;
        try {
            return $step();
        } finally {
            $this->outside = false;
        }
    }

    public function run(ProcessSpec $command, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
    {
        if ($this->outside) {
            $this->exempt[] = $command;
        } else {
            $this->covered[] = $command;
        }
        return parent::run($command, $policy);
    }

    /**
     * @param list<ProcessSpec> $commands
     * @return list<ProcessSpec> those whose arguments contain the text
     */
    public static function naming(array $commands, string $text): array
    {
        return array_filter($commands, static fn(ProcessSpec $command): bool => str_contains(implode(' ', $command->argv), $text)) |> array_values(...);
    }
}

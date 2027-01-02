<?php

declare(strict_types=1);

namespace Baander\Process\Execution;

/** An executor whose commands share one deadline. */
interface DeadlineExecutor extends CommandExecutor
{
    /**
     * Runs a step that has to reach its own end once it has begun. The deadline does not stop it,
     * and its time does not count for the commands after it. A signal still ends it.
     *
     * @template T
     * @param \Closure(): T $step
     * @return T
     */
    public function outsideDeadline(\Closure $step): mixed;
}

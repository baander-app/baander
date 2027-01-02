<?php

declare(strict_types=1);

namespace Baander\Process\Execution;

/** Looks at a running process at intervals, for a step whose duration nobody can know beforehand. */
final readonly class ProcessWatch
{
    /** @param \Closure(float): void $look takes the seconds since the process started; it may run other processes */
    public function __construct(public \Closure $look, public float $everySeconds = 60.0)
    {
        if (!is_finite($everySeconds) || $everySeconds <= 0) {
            throw new \InvalidArgumentException('A process watch requires a positive finite interval.');
        }
    }
}

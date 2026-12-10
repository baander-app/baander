<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;

/**
 * One loop of a worker role in a form a cooperative host can interleave with other roles' loops
 * in one process: each step does one bounded pass and returns, so no loop holds the process
 * while another one is due.
 */
interface CooperativeLoop
{
    /**
     * Runs one pass. A stop request may end the pass early, before its next unit of work.
     *
     * @param Closure():bool $stopRequested
     *
     * @return float the monotonic time, in seconds on the `hrtime()` scale, at which the next pass is due
     */
    public function step(Closure $stopRequested): float;
}

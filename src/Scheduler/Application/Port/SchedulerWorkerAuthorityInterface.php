<?php

declare(strict_types=1);

namespace App\Scheduler\Application\Port;

interface SchedulerWorkerAuthorityInterface
{
    /**
     * Require the scheduler worker's current, unexpired deployment authority. A check without an
     * answer passes while the lease that was confirmed last cannot have ended.
     * A point-in-time check grants no lease ownership and cannot fence later effects.
     * @throws \RuntimeException If scheduler authority is missing, invalid or no longer confirmed.
     */
    public function assertActive(): void;
}

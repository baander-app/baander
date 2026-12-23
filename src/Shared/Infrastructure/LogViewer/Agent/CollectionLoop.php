<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer\Agent;

/**
 * Runs one collection cycle per second from a faster timer; a pending retirement checkpoint starts
 * at the next tick, so its deadline is not spent waiting. A cycle yields inside its Docker reads,
 * and the timer starts a coroutine per tick, so the flag keeps a second cycle off the sessions and
 * generators the first one holds, however long that one takes. Every Docker read has a deadline, so
 * it does end.
 */
final class CollectionLoop
{
    private const float CYCLE_SECONDS = 1.0;
    private const float SPOOL_SECONDS = 60.0;

    private bool $running = false;
    private float $nextCycle = 0.0;
    private float $nextSpool = 0.0;

    /** @param \Closure(\Throwable): void $report receives the failure that ended a cycle */
    public function __construct(private readonly Collector $collector, private readonly CheckpointExchange $exchange, private readonly \Closure $report)
    {
    }

    public function tick(): void
    {
        if ($this->running) {
            return;
        }
        $this->running = true;
        try {
            $now = microtime(true);
            if ($this->exchange->pending() || $now >= $this->nextSpool) {
                $this->nextSpool = $now + self::SPOOL_SECONDS;
                $this->exchange->process($this->collector);
            }
            if ($now >= $this->nextCycle) {
                $this->nextCycle = $now + self::CYCLE_SECONDS;
                $this->collector->tick();
            }
        } catch (\Throwable $error) {
            ($this->report)($error);
        } finally {
            $this->running = false;
        }
    }
}

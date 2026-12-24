<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\LogViewer\Agent;

use App\Shared\Infrastructure\LogViewer\LogStorageLimitException;

/**
 * Runs one collection cycle per second from a faster timer; a pending retirement checkpoint starts
 * at the next tick, so its deadline is not spent waiting. A cycle yields inside its Docker reads,
 * and the timer starts a coroutine per tick, so the flag keeps a second cycle off the sessions and
 * generators the first one holds, however long that one takes. Every Docker read has a deadline, so
 * it does end, and a cycle with a backlog ends early for a pending checkpoint.
 */
final class CollectionLoop
{
    private const float CYCLE_SECONDS = 1.0;
    private const float SPOOL_SECONDS = 60.0;

    private bool $running = false;
    private float $nextCycle = 0.0;
    private float $nextSpool = 0.0;
    private ?float $stopBy = null;

    /**
     * @param \Closure(\Throwable): void $report receives the failure that ended a cycle
     * @param \Closure(): mixed          $yield  lets the worker serve requests between two records of a long cycle
     */
    public function __construct(private readonly Collector $collector, private readonly CheckpointExchange $exchange, private readonly \Closure $report, private readonly \Closure $yield)
    {
    }

    /** Ends collection and writes the records a restart may not find again to the disk store, for at most this long. */
    public function stop(float $seconds): void
    {
        $this->stopBy = microtime(true) + $seconds;
        if (!$this->running) {
            $this->keepRecords();
        }
    }

    private function keepRecords(): void
    {
        $refusal = null;
        while (microtime(true) < $this->stopBy) {
            try {
                if (!$this->collector->keepUnrepeatableRecords()) {
                    return;
                }
                $refusal = null;
            } catch (LogStorageLimitException $refusal) {
                // Each attempt reclaims a bounded part of a store that is over its budget.
                usleep(100000);
            } catch (\Throwable $error) {
                ($this->report)($error);

                return;
            }
        }
        if (null !== $refusal) {
            ($this->report)($refusal);
        }
    }

    private function pause(): bool
    {
        ($this->yield)();

        return null !== $this->stopBy || $this->exchange->pending();
    }

    public function tick(): void
    {
        if ($this->running || null !== $this->stopBy) {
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
                $this->collector->tick(pause: $this->pause(...));
            }
        } catch (\Throwable $error) {
            ($this->report)($error);
        } finally {
            $this->running = false;
            if (null !== $this->stopBy) {
                $this->keepRecords();
            }
        }
    }
}

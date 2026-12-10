<?php

declare(strict_types=1);

namespace App\Scheduler\Infrastructure\Process;

use App\Scheduler\Application\Port\SchedulerWorkerAuthorityInterface;
use App\Scheduler\Application\Service\SchedulerOccurrenceRelay;
use App\Scheduler\Application\Service\SchedulerRecoveryPoller;
use App\Shared\Infrastructure\Worker\CooperativeLoop;
use App\Shared\Infrastructure\Worker\StopSignals;
use Closure;
use Psr\Log\LoggerInterface;
use Swoole\Coroutine;
use Throwable;

/**
 * CLI cadence for bounded batches; database and transport calls have no wall-clock deadline here.
 * Recovery and occurrence relay each run one second after their previous pass completed.
 */
final class SchedulerWorkerRunner implements CooperativeLoop
{
    private readonly Closure $clock;
    private readonly Closure $wait;
    private ?float $lastTime = null;
    private float $recoveryAt = 0.0;
    private float $relayAt = 0.0;

    /**
     * @param Closure():float|null $clock
     * @param Closure(float):void|null $wait
     */
    public function __construct(
        private readonly SchedulerRecoveryPoller $recovery,
        private readonly SchedulerOccurrenceRelay $relay,
        private readonly SchedulerWorkerAuthorityInterface $authority,
        private readonly LoggerInterface $logger,
        ?Closure $clock = null,
        ?Closure $wait = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->wait = $wait ?? static function (float $seconds): void {
            usleep(max(1, (int) ceil($seconds * 1e6)));
        };
    }

    /** TERM and INT request a stop through the asynchronous disposition every worker loop uses. */
    public function runUntilSignalled(): void
    {
        self::assertCli();
        StopSignals::observe(function (Closure $stopRequested): void {
            $this->run($stopRequested);
        });
    }

    /** @param Closure():bool $stopRequested */
    public function run(Closure $stopRequested): void
    {
        self::assertCli();
        while (!$this->shouldStop($stopRequested)) {
            $due = $this->step($stopRequested);
            if ($this->shouldStop($stopRequested)) {
                return;
            }
            $remaining = $due - $this->readTime();
            if ($remaining > 0) {
                ($this->wait)(min(0.1, $remaining));
            }
        }
    }

    /**
     * Runs whichever of recovery and occurrence relay is due, each after a fresh authority check.
     * A stop request ends the pass before its next check or phase.
     *
     * @param Closure():bool $stopRequested
     */
    public function step(Closure $stopRequested): float
    {
        $now = $this->readTime();
        if ($now >= $this->recoveryAt) {
            if ($this->shouldStop($stopRequested)) {
                return $this->nextDue();
            }
            $this->authority->assertActive();
            if ($this->shouldStop($stopRequested)) {
                return $this->nextDue();
            }
            try {
                $this->recovery->recoverPending(10, 60);
            } catch (Throwable) {
                $this->logger->error('Scheduler worker recovery pass failed.');
            }
            $this->recoveryAt = $this->nextRun($this->readTime());
        }
        $now = $this->readTime();
        if ($now >= $this->relayAt) {
            if ($this->shouldStop($stopRequested)) {
                return $this->nextDue();
            }
            $this->authority->assertActive();
            if ($this->shouldStop($stopRequested)) {
                return $this->nextDue();
            }
            try {
                $this->relay->dispatchPending(100);
            } catch (Throwable) {
                $this->logger->error('Scheduler worker relay pass failed.');
            }
            $this->relayAt = $this->nextRun($this->readTime());
        }

        return $this->nextDue();
    }

    private static function assertCli(): void
    {
        if (PHP_SAPI !== 'cli' || (extension_loaded('swoole') && Coroutine::getCid() > 0)) {
            throw new \LogicException('Scheduler worker requires CLI outside an active coroutine.');
        }
    }

    private function nextDue(): float
    {
        return min($this->recoveryAt, $this->relayAt);
    }

    /**
     * Signal state can change between calls, including during a phase.
     * @param Closure():bool $stopRequested
     * @phpstan-impure
     */
    private function shouldStop(Closure $stopRequested): bool
    {
        return $stopRequested();
    }

    private function readTime(): float
    {
        $now = ($this->clock)();
        if (!is_finite($now) || $now < 0 || ($this->lastTime !== null && $now < $this->lastTime)) {
            throw new \InvalidArgumentException('Scheduler worker requires finite, non-negative, non-decreasing monotonic time.');
        }
        $this->lastTime = $now;
        return $now;
    }

    private function nextRun(float $completedAt): float
    {
        $next = $completedAt + 1.0;
        if (!is_finite($next) || $next <= $completedAt) {
            throw new \InvalidArgumentException('Scheduler worker clock cannot represent its next interval.');
        }
        return $next;
    }
}

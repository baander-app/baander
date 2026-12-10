<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Runs several worker roles' loops in one process: it steps each loop when its pass is due,
 * sleeps until the nearest due time, and serves one stop disposition for all of them. A loop's
 * step must stay short, because every other loop waits for it.
 *
 * The process recycles itself: at its soft heap threshold or its lifetime it closes admission
 * on the loops that launch children, keeps stepping until every child has exited and been
 * reaped, and returns. While it waits, the hard `memory_limit` above the threshold still bounds
 * the heap: reaching it is a fatal error, and the supervisor sees a failed role.
 */
#[Exclude]
final class CooperativeLoopHost
{
    /**
     * Share of the PHP heap limit at which the planned recycle begins: 96 of 128 MiB on a compact
     * host, several times the booted kernel holding all three loops. The quarter above it is the
     * room the loops keep running in while a media job admitted earlier finishes.
     */
    public const int SOFT_HEAP_PERCENT = 75;
    public const float LIFETIME_SECONDS = 86400.0;

    private Closure $clock;
    private Closure $wait;
    private Closure $heapBytes;

    /**
     * @param array<string, CooperativeLoop> $loops stepped in this order when several are due together
     * @param Closure(string):void|null $onRecycle called once, with `heap` or `lifetime`, when the planned recycle begins
     * @param Closure():float|null $clock monotonic seconds on the scale the loops' due times use
     * @param Closure(float):void|null $wait
     * @param Closure():int|null $heapBytes
     */
    public function __construct(
        private readonly array $loops,
        private readonly int $softHeapBytes,
        private readonly float $lifetimeSeconds = self::LIFETIME_SECONDS,
        private readonly ?Closure $onRecycle = null,
        ?Closure $clock = null,
        ?Closure $wait = null,
        ?Closure $heapBytes = null,
    ) {
        if ($loops === []) {
            throw new InvalidArgumentException('A loop host requires at least one cooperative loop.');
        }
        if ($softHeapBytes < 1 || !is_finite($lifetimeSeconds) || $lifetimeSeconds <= 0) {
            throw new InvalidArgumentException('A loop host requires a positive soft heap threshold and lifetime.');
        }
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->wait = $wait ?? static function (float $seconds): void {
            usleep(max(1, (int) ceil($seconds * 1e6)));
        };
        $this->heapBytes = $heapBytes ?? static fn (): int => memory_get_usage(true);
    }

    /** The soft heap threshold for a process whose `memory_limit` is the profile's PHP heap. */
    public static function softHeapBytes(int $phpHeapMiB): int
    {
        return intdiv($phpHeapMiB * 1024 * 1024 * self::SOFT_HEAP_PERCENT, 100);
    }

    /** @param Closure():void|null $ready called once before the first pass */
    public function runUntilSignalled(?Closure $ready = null): void
    {
        StopSignals::observe(function (Closure $stopRequested) use ($ready): void {
            $this->run($stopRequested, $ready);
        });
    }

    /**
     * Returns after a stop request, once the current step has finished and every child has been
     * drained, or after a planned recycle, once every child has exited on its own. A step that
     * throws drains the children and rethrows, so the process exits non-zero.
     *
     * @param Closure():bool $stopRequested
     * @param Closure():void|null $ready called once before the first pass
     */
    public function run(Closure $stopRequested, ?Closure $ready = null): void
    {
        try {
            $this->loop($stopRequested, $ready);
        } catch (\Throwable $error) {
            try {
                $this->drain();
            } catch (\Throwable) {
                // The step's failure stays the cause; the exit is non-zero either way.
            }
            throw $error;
        }
        $this->drain();
    }

    /**
     * @param Closure():bool $stopRequested
     * @param Closure():void|null $ready
     */
    private function loop(Closure $stopRequested, ?Closure $ready): void
    {
        $startedAt = ($this->clock)();
        $due = array_fill_keys(array_keys($this->loops), $startedAt);
        if ($this->shouldStop($stopRequested)) {
            return;
        }
        $ready?->__invoke();
        $recycling = false;
        while (!$this->shouldStop($stopRequested)) {
            if (!$recycling) {
                $reason = $this->recycleReason($startedAt);
                if ($reason !== null) {
                    $recycling = true;
                    foreach ($this->owners() as $owner) {
                        $owner->closeAdmission();
                    }
                    $this->onRecycle?->__invoke($reason);
                }
            }
            if ($recycling && !$this->holdsDescendants()) {
                return;
            }
            foreach ($this->loops as $name => $loop) {
                if ($this->shouldStop($stopRequested)) {
                    return;
                }
                if (($this->clock)() >= $due[$name]) {
                    $due[$name] = $this->step($loop, $stopRequested);
                }
            }
            $remaining = min($due) - ($this->clock)();
            if ($remaining > 0 && !$this->shouldStop($stopRequested)) {
                ($this->wait)($remaining);
            }
        }
    }

    /** @param Closure():bool $stopRequested */
    private function step(CooperativeLoop $loop, Closure $stopRequested): float
    {
        $next = $loop->step($stopRequested);
        if (!is_finite($next)) {
            throw new \UnexpectedValueException('A cooperative loop returned a due time that is not finite.');
        }

        return $next;
    }

    private function recycleReason(float $startedAt): ?string
    {
        return match (true) {
            ($this->heapBytes)() >= $this->softHeapBytes => 'heap',
            ($this->clock)() - $startedAt >= $this->lifetimeSeconds => 'lifetime',
            default => null,
        };
    }

    private function holdsDescendants(): bool
    {
        return array_any($this->owners(), static fn (DescendantOwningLoop $owner): bool => $owner->holdsDescendants());
    }

    /** Drains every owner, then reports the first owner whose children outlived its deadline. */
    private function drain(): void
    {
        $failure = null;
        foreach ($this->owners() as $owner) {
            try {
                $owner->drain();
            } catch (\Throwable $error) {
                $failure ??= $error;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    /** @return list<DescendantOwningLoop> */
    private function owners(): array
    {
        return array_filter($this->loops, static fn (CooperativeLoop $loop): bool => $loop instanceof DescendantOwningLoop)
            |> array_values(...);
    }

    /**
     * Signal state can change between calls.
     *
     * @param Closure():bool $stopRequested
     *
     * @phpstan-impure
     */
    private function shouldStop(Closure $stopRequested): bool
    {
        return $stopRequested();
    }
}

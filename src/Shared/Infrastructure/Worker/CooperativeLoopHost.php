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
 * The process recycles itself, returning at the first point between steps at which no loop
 * holds a child, because a process that reserves descendants must leave none behind. At its
 * soft heap threshold it first closes admission on the loops that launch children, so the
 * wait ends once the running children exit. At its lifetime it keeps admitting: age does not
 * grow the heap, and closed admission would hold queued work behind the longest running child.
 * A lifetime recycle that reaches the heap threshold while it waits closes admission then.
 * While the process waits, the hard `memory_limit` above the threshold still bounds the heap:
 * reaching it is a fatal error, and the supervisor sees a failed role.
 */
#[Exclude]
final class CooperativeLoopHost
{
    /**
     * Share of the PHP heap limit at which the heap recycle begins: 96 of 128 MiB on a compact
     * host, several times the booted kernel holding all three loops. The quarter above it is the
     * room the loops keep running in while a media job admitted earlier finishes.
     */
    public const int SOFT_HEAP_PERCENT = 75;
    public const float LIFETIME_SECONDS = 86400.0;
    public const string HEAP = 'heap';
    public const string LIFETIME = 'lifetime';

    private Closure $clock;
    private Closure $wait;
    private Closure $heapBytes;

    /**
     * @param array<string, CooperativeLoop> $loops stepped in this order when several are due together
     * @param Closure(string):void|null $onRecycle called with the rule that starts the recycle, `heap` or `lifetime`, and
     *        once more with `heap` when a lifetime recycle reaches the heap threshold and closes admission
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
     * drained, or after a planned recycle, once no child runs. A step that throws drains the
     * children and rethrows, so the process exits non-zero.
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
        $recycle = null;
        while (!$this->shouldStop($stopRequested)) {
            $recycle = $this->recycle($recycle, $startedAt);
            if ($recycle !== null && !$this->holdsDescendants()) {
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

    /**
     * @param self::HEAP|self::LIFETIME|null $current
     *
     * @return self::HEAP|self::LIFETIME|null
     */
    private function recycle(?string $current, float $startedAt): ?string
    {
        if ($current !== self::HEAP && ($this->heapBytes)() >= $this->softHeapBytes) {
            foreach ($this->owners() as $owner) {
                $owner->closeAdmission();
            }
            $this->onRecycle?->__invoke(self::HEAP);

            return self::HEAP;
        }
        if ($current === null && ($this->clock)() - $startedAt >= $this->lifetimeSeconds) {
            $this->onRecycle?->__invoke(self::LIFETIME);

            return self::LIFETIME;
        }

        return $current;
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

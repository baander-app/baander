<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use Closure;
use Swoole\Coroutine;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;

/**
 * Work that outlives its request, in a coroutine with pooled services of its own; outside a coroutine it runs at
 * once. A draining worker waits for it (WorkerDrain). Shortly before the worker ends, InFlightStreamAborter cancels
 * what is left: the wait of such work then throws, and the work has to say what it did not do.
 */
final class BackgroundWork
{
    /** @var array<int, true> by coroutine */
    private array $running = [];

    public function __construct(private readonly CoWrapper $coroutines) {}

    public function run(Closure $work): void
    {
        if (!Async::inCoroutine()) {
            $work();

            return;
        }
        $this->coroutines->go(function () use ($work): void {
            $id = Coroutine::getCid();
            $this->running[$id] = true;
            try {
                $work();
            } catch (\Throwable $failure) {
                // Uncaught, it would end the worker. Its text may hold what the work must not tell.
                error_log(sprintf('[BackgroundWork] Work after a request failed: %s', $failure::class));
            } finally {
                unset($this->running[$id]);
            }
        });
    }

    public function isIdle(): bool
    {
        return $this->running === [];
    }

    /** Ends the wait that each coroutine is in; called again until the worker is idle. */
    public function abortAll(): void
    {
        foreach (array_keys($this->running) as $id) {
            Coroutine::cancel($id);
        }
    }
}

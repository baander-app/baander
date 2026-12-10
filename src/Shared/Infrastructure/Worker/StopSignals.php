<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Worker;

use Closure;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The stop disposition of the worker loops: SIGTERM and SIGINT set a stop flag through
 * asynchronous pcntl handlers, so a signal that arrives during blocking I/O or a sleep is
 * observed at the loop's next check, and the previous handlers and async mode return afterwards.
 */
#[Exclude]
final class StopSignals
{
    /**
     * @template T
     *
     * @param Closure(Closure():bool):T $body receives the stop predicate
     *
     * @return T
     */
    public static function observe(Closure $body): mixed
    {
        if (!function_exists('pcntl_async_signals')) {
            throw new \LogicException('Worker stop signals require the pcntl extension.');
        }
        $stopping = false;
        $previousAsync = pcntl_async_signals(true);
        $term = pcntl_signal_get_handler(SIGTERM);
        $interrupt = pcntl_signal_get_handler(SIGINT);
        $stop = static function () use (&$stopping): void {
            $stopping = true;
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        try {
            return $body(static function () use (&$stopping): bool {
                return $stopping;
            });
        } finally {
            pcntl_signal(SIGTERM, $term);
            pcntl_signal(SIGINT, $interrupt);
            pcntl_async_signals($previousAsync);
        }
    }
}

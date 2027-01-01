<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use Closure;
use Swoole\Coroutine\Channel;

/**
 * Runs the work of each connection in the order it arrived, one piece at a time. Swoole starts a coroutine per
 * WebSocket frame, so a frame whose work waits is overtaken by the next one. Connections do not wait for each other.
 * Outside a coroutine nothing can wait, and the work runs at once.
 */
final class ConnectionTurns
{
    /** @var array<int, list<Channel>> the coroutines that wait, by connection; a connection without work has no entry */
    private array $waiting = [];

    /**
     * @param int|null $bound the most pieces of work that may wait for this connection
     * @return bool false when the bound is reached and the work was not taken
     */
    public function run(int $connection, Closure $work, ?int $bound = null): bool
    {
        if (!Async::inCoroutine()) {
            $work();

            return true;
        }
        if (!isset($this->waiting[$connection])) {
            $this->waiting[$connection] = [];
        } elseif ($bound !== null && count($this->waiting[$connection]) >= $bound) {
            return false;
        } else {
            $turn = new Channel(1);
            $this->waiting[$connection][] = $turn;
            $turn->pop();
        }

        try {
            $work();
        } finally {
            $next = array_shift($this->waiting[$connection]);
            if ($next === null) {
                unset($this->waiting[$connection]);
            } else {
                $next->push(true);
            }
        }

        return true;
    }
}

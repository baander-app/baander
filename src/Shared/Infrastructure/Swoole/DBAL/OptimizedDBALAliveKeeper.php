<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole\DBAL;

use Closure;
use Doctrine\DBAL\Connection;
use SwooleBundle\SwooleBundle\Bridge\Doctrine\DBAL\DBALAliveKeeper;
use WeakMap;

/** Pings each connection of the worker at most once per interval. */
final class OptimizedDBALAliveKeeper implements DBALAliveKeeper
{
    /** @var WeakMap<Connection, float> when each connection last answered a ping, in seconds of the clock */
    private WeakMap $answeredAt;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock */
    public function __construct(
        private readonly DBALAliveKeeper $decorated,
        private readonly int $pingIntervalInSeconds = 0,
        ?Closure $clock = null,
    ) {
        $this->answeredAt = new WeakMap();
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    public function keepAlive(Connection $connection, string $connectionName): void
    {
        $answeredAt = $this->answeredAt[$connection] ?? null;
        if ($answeredAt !== null && ($this->clock)() - $answeredAt < $this->pingIntervalInSeconds) {
            return;
        }

        $this->decorated->keepAlive($connection, $connectionName);
        $this->answeredAt[$connection] = ($this->clock)();
    }
}

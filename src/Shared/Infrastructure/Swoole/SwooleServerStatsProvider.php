<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Server\Exception\UninitializedException;
use SwooleBundle\SwooleBundle\Server\HttpServer;

/** The running web server's counters. A console command or a test has no server, so it gets none. */
final readonly class SwooleServerStatsProvider
{
    public function __construct(
        private HttpServer $httpServer,
    ) {
    }

    /** @return array<string, int> Server::stats(); `coroutine_num` counts this worker only, the others the whole server */
    public function getStats(): array
    {
        return $this->server()?->stats() ?? [];
    }

    /** The number of the worker that runs this code, or null outside one. */
    public function getWorkerId(): ?int
    {
        return $this->server()?->worker_id;
    }

    private function server(): ?Server
    {
        try {
            return $this->httpServer->getServer();
        } catch (UninitializedException) {
            return null;
        }
    }
}

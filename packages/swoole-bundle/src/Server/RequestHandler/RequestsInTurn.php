<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\RequestHandler;

use Swoole\Coroutine;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\InFlightStreams;

/**
 * Handles the requests of one connection one after another. A client may send the next request before
 * it has the whole answer to the last one, and Swoole then runs both at once: the second answer would
 * land inside a body that a coroutine is still sending.
 */
final class RequestsInTurn implements RequestHandler
{
    private const float SHORTEST_PAUSE_SECONDS = 0.001;
    private const float LONGEST_PAUSE_SECONDS = 0.1;

    /** @var array<int, int> the requests that arrived, by connection; only for those with one in hand */
    private array $arrived = [];

    /** @var array<int, int> how many of them were handled */
    private array $handled = [];

    public function __construct(
        private readonly RequestHandler $decorated,
        private readonly InFlightStreams $streams,
    ) {}

    public function handle(Request $request, Response $response): void
    {
        $connection = $response->fd;
        $before = $this->arrived[$connection] ?? 0;
        $this->arrived[$connection] = $before + 1;
        $pause = self::SHORTEST_PAUSE_SECONDS;
        while (($this->handled[$connection] ?? 0) < $before || $this->streams->isSending($connection)) {
            Coroutine::sleep($pause);
            $pause = min(self::LONGEST_PAUSE_SECONDS, 2 * $pause);
        }
        try {
            $this->decorated->handle($request, $response);
        } finally {
            $this->handled[$connection] = $before + 1;
            if ($this->arrived[$connection] === $before + 1) {
                unset($this->arrived[$connection], $this->handled[$connection]);
            }
        }
    }
}

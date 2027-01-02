<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole\Drain;

use App\Shared\Infrastructure\Swoole\BackgroundWork;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation\InFlightStreams;

/**
 * Cuts the streamed responses the bundle's StreamedResponseProcessor is sending in this worker:
 * each connection is reset without the response's end, and each writing coroutine's wait is
 * cancelled, so it stops at its next cancellation checkpoint, including after yielding an
 * audio chunk or resuming Async::sleep(), which throws CoroutineCanceledException. Work that a request
 * left behind is cancelled in the same way.
 */
final readonly class InFlightStreamAborter implements WorkerStreamAborterInterface
{
    public function __construct(private InFlightStreams $streams, private ?BackgroundWork $background = null)
    {
    }

    public function abortAll(): void
    {
        $this->streams->abortAll();
        $this->background?->abortAll();
    }
}

<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole\Drain;

use App\Shared\Application\Port\ServerDrainStateInterface;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerExitedEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Cuts the streams of a worker that a reload replaces, shortly before Swoole ends it.
 *
 * The new worker takes the new requests meanwhile, so the old one keeps sending for as long as Swoole
 * lets it (max_wait_time), and short downloads finish. The master keeps the connections of a worker
 * that ended: without the cut, a client would wait for the rest of its film until the heartbeat closes
 * the connection, instead of asking for it again. In a draining server, WorkerDrain does this.
 */
final class ReloadStreamCutSubscriber implements EventSubscriberInterface
{
    private bool $scheduled = false;

    public function __construct(
        private readonly ServerDrainStateInterface $drain,
        private readonly WorkerStreamAborterInterface $streams,
        private readonly DrainBudget $budget,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerExitedEvent::NAME => 'onWorkerExited'];
    }

    /** Swoole runs WorkerExit again and again while the worker is still busy. */
    public function onWorkerExited(): void
    {
        if ($this->scheduled || $this->drain->isDraining()) {
            return;
        }
        $this->scheduled = true;
        // Swoole counts max_wait_time in whole seconds and can end the worker up to one second earlier.
        $delay = ($this->budget->maxWaitSeconds - 1) * 1000 - WorkerDrain::STREAM_CUT_LEAD_MILLISECONDS;
        if ($delay > 0) {
            Timer::after($delay, $this->streams->abortAll(...));
        } else {
            $this->streams->abortAll();
        }
    }
}

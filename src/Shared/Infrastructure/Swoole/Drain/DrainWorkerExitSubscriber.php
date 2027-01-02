<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole\Drain;

use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Application\Port\WorkerTimerInterface;
use App\Shared\Infrastructure\Health\HealthMonitorSubscriber;
use App\Shared\Infrastructure\Swoole\WorkerMemoryReporter;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerExitedEvent;
use SwooleBundle\SwooleBundle\Server\WorkerHandler\CoroutineWatchdogWorkerStartHandler;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Clears the timers of a worker that stops: the Shared timers it holds, and every timer another
 * context tagged with WorkerTimerInterface.
 *
 * Once Swoole has signalled a worker, the worker runs WorkerExit, again and again, until its
 * event loop is empty, and a timer left in it keeps the loop running until Swoole kills the
 * worker at max_wait_time. In a draining server this subscriber clears them on the first WorkerExit.
 * QoL and Transcode stop their own timers and encoders from their own WorkerExit subscribers.
 *
 * A worker that a reload replaces keeps them until shortly before Swoole ends it, because it still
 * holds its WebSockets. Cleared only when the worker stops, a timer that queries the database
 * would leave a query behind that waits, and a transaction cut off in the middle.
 *
 * WorkerExit runs outside any coroutine; nothing here uses a pooled service.
 */
final class DrainWorkerExitSubscriber implements EventSubscriberInterface
{
    private bool $cleared = false;
    private bool $scheduled = false;

    public function __construct(
        private readonly ServerDrainStateInterface $drain,
        private readonly WorkerDrain $workerDrain,
        private readonly HealthMonitorSubscriber $healthMonitor,
        private readonly WorkerMemoryReporter $memoryReporter,
        /** @var iterable<WorkerTimerInterface> */
        #[AutowireIterator(WorkerTimerInterface::class)]
        private readonly iterable $workerTimers,
        private readonly DrainBudget $budget,
        private readonly ?CoroutineWatchdogWorkerStartHandler $coroutineWatchdog = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerExitedEvent::NAME => 'onWorkerExited'];
    }

    public function onWorkerExited(WorkerExitedEvent $event): void
    {
        if ($this->drain->isDraining()) {
            $this->clear();

            return;
        }
        if ($this->scheduled) {
            return;
        }
        $this->scheduled = true;
        $delay = $this->budget->reloadMilliseconds();
        if ($delay > 0) {
            Timer::after($delay, $this->clear(...));
        } else {
            $this->clear();
        }
    }

    private function clear(): void
    {
        if ($this->cleared) {
            return;
        }
        $this->cleared = true;

        $this->workerDrain->stop();
        $this->healthMonitor->stop();
        $this->memoryReporter->stop();
        foreach ($this->workerTimers as $timer) {
            $timer->stop();
        }
        $this->coroutineWatchdog?->stop();
    }
}

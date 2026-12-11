<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Messenger;

use App\Shared\Infrastructure\Worker\BootstrapMemory;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

/**
 * A consumer's bootstrap ends when its Messenger worker starts. The release listens last, so it
 * also returns what the other start listeners allocated, the heartbeat's first write among them.
 */
final class ConsumerBootstrapMemorySubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [WorkerStartedEvent::class => ['onWorkerStarted', PHP_INT_MIN]];
    }

    public function onWorkerStarted(): void
    {
        BootstrapMemory::release();
    }
}

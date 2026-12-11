<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\Infrastructure\Messenger;

use App\Shared\Infrastructure\Messenger\ConsumerBootstrapMemorySubscriber;
use App\Shared\Infrastructure\Messenger\WorkerHeartbeatSubscriber;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

final class ConsumerBootstrapMemoryWiringTest extends KernelTestCase
{
    public function testAConsumerReleasesItsBootstrapMemoryOnceAfterEveryOtherWorkerStartListener(): void
    {
        self::bootKernel();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $listeners = array_map(
            static fn (mixed $listener): string => is_array($listener) && is_object($listener[0]) ? $listener[0]::class : get_debug_type($listener),
            $dispatcher->getListeners(WorkerStartedEvent::class),
        );

        self::assertSame(1, array_count_values($listeners)[ConsumerBootstrapMemorySubscriber::class] ?? 0);
        self::assertSame(ConsumerBootstrapMemorySubscriber::class, $listeners[array_key_last($listeners)]);
        self::assertContains(WorkerHeartbeatSubscriber::class, $listeners);
    }
}

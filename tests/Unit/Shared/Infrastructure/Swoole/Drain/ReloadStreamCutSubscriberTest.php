<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Swoole\Drain;

use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Infrastructure\Swoole\Drain\DrainBudget;
use App\Shared\Infrastructure\Swoole\Drain\ReloadStreamCutSubscriber;
use App\Shared\Infrastructure\Swoole\Drain\WorkerStreamAborterInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Swoole\Server;
use Swoole\Timer;

/** OpenFileTransferTest shows on a real server that the cut comes before Swoole ends the worker. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReloadStreamCutSubscriberTest extends TestCase
{
    private int $cuts = 0;

    protected function tearDown(): void
    {
        Timer::clearAll();
    }

    public function testAReloadingWorkerCutsItsStreamsOnceNearTheEndOfItsTime(): void
    {
        // A constructed server keeps the timers' event loop from running when the test ends.
        $server = new Server('127.0.0.1', 0);
        $subscriber = $this->subscriber(new DrainBudget(30), draining: false);
        $subscriber->onWorkerExited();
        $subscriber->onWorkerExited();

        $timers = iterator_to_array(Timer::list());
        self::assertCount(1, $timers);
        // The time counts from the start of the timers, which can lie a moment back.
        self::assertEqualsWithDelta(4500, Timer::info($timers[0])['exec_msec'] ?? null, 100, 'Swoole ends the worker after five to six seconds.');
        self::assertSame(0, $this->cuts);
        self::assertGreaterThan(0, $server->port);
    }

    public function testAWorkerWithoutTimeToWaitCutsItsStreamsAtOnce(): void
    {
        $subscriber = $this->subscriber(new DrainBudget(DrainBudget::MINIMUM_DEADLINE_SECONDS), draining: false);
        $subscriber->onWorkerExited();
        $subscriber->onWorkerExited();

        self::assertSame(1, $this->cuts);
    }

    public function testADrainingWorkerLeavesTheCutToItsDrain(): void
    {
        $this->subscriber(new DrainBudget(DrainBudget::MINIMUM_DEADLINE_SECONDS), draining: true)->onWorkerExited();

        self::assertSame(0, $this->cuts);
        self::assertSame(0, Timer::stats()['num']);
    }

    private function subscriber(DrainBudget $budget, bool $draining): ReloadStreamCutSubscriber
    {
        $drain = $this->createStub(ServerDrainStateInterface::class);
        $drain->method('isDraining')->willReturn($draining);
        $streams = $this->createStub(WorkerStreamAborterInterface::class);
        $streams->method('abortAll')->willReturnCallback(function (): void {
            ++$this->cuts;
        });

        return new ReloadStreamCutSubscriber($drain, $streams, $budget);
    }
}

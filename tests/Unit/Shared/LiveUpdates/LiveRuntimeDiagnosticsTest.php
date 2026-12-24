<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\LiveUpdates;

use App\Shared\Application\LiveUpdates\LiveChangeProjector;
use App\Shared\Application\LiveUpdates\LiveFamily;
use App\Shared\Application\LiveUpdates\LivePipelineHealth;
use App\Shared\Application\LiveUpdates\LiveSnapshot;
use App\Shared\Application\LiveUpdates\LiveSnapshotReader;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\LiveUpdates\LiveConnectionState;
use App\Shared\Infrastructure\LiveUpdates\LiveFrameSender;
use App\Shared\Infrastructure\LiveUpdates\LiveUpdateRuntime;
use App\Shared\Infrastructure\Swoole\Control\Operation\DebugStatsOperation;
use App\Shared\Infrastructure\Swoole\SwoolePoolStatsProvider;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Coroutine;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as SwooleBridge;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Server\Config\Socket;
use SwooleBundle\SwooleBundle\Server\HttpServer;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;

final class LiveRuntimeDiagnosticsTest extends TestCase
{
    private bool $failRead = false;
    private bool $failProjection = true;
    private ?int $pendingAge = 42;
    private bool $overloaded = false;

    public function testDebugOperationReportsUnknownBacklogWithoutTouchingDatabasePorts(): void
    {
        if (!function_exists('posix_getuid')) {
            self::markTestSkipped('Worker process diagnostics require POSIX.');
        }
        $reader = $this->createMock(LiveSnapshotReader::class);
        $reader->expects(self::never())->method('read');
        $projector = $this->createMock(LiveChangeProjector::class);
        $projector->expects(self::never())->method('project');
        [$runtime] = $this->runtime($reader, $projector);
        $operation = $this->statsOperation($runtime, []);
        self::assertSame([
            'projector_enabled' => false,
            'last_successful_projection_check_age_ms' => null,
            'last_successful_reconciliation_age_ms' => null,
            'max_subscription_read_age_ms' => null,
            'backlog_observed' => false,
            'last_observed_oldest_pending_age_ms' => null,
            'projection_error_count' => 0,
            'read_error_count' => 0,
            'active_subscriptions' => 0,
            'pending_send_count' => 0,
            'slow_peer_close_count' => 0,
        ], $operation->handle([])['live_updates']);
    }

    public function testDebugOperationReportsTheRequestsItsWorkerReceived(): void
    {
        if (!function_exists('posix_getuid')) {
            self::markTestSkipped('Worker process diagnostics require POSIX.');
        }
        [$runtime] = $this->runtime($this->createStub(LiveSnapshotReader::class), $this->createStub(LiveChangeProjector::class));

        $stats = $this->statsOperation($runtime, ['request_count' => 90, 'worker_request_count' => 27])->handle([]);

        self::assertSame(['received' => 27], $stats['requests']);
        self::assertSame(['received' => null], $this->statsOperation($runtime, [])->handle([])['requests']);
    }

    public function testAnOutageLogsOneRecordPerTimerAndItsRecoveryAnother(): void
    {
        $reader = $this->createStub(LiveSnapshotReader::class);
        $reader->method('read')->willReturnCallback(fn (): LiveSnapshot => $this->failRead
            ? throw new \RuntimeException('Unavailable revision read.')
            : new LiveSnapshot([LiveFamily::Catalog], str_repeat('a', 16), ['catalog:user:principal' => '1'], new LivePipelineHealth(null)));
        $projector = $this->createStub(LiveChangeProjector::class);
        $projector->method('project')->willReturnCallback(fn (): int => $this->failProjection ? throw new \RuntimeException('Unavailable projection.') : 0);
        $records = new TestHandler();
        [$runtime, , $registry] = $this->runtime($reader, $projector, new Logger('test', [$records]));
        $principal = Uuid::v7();
        $registry->addConnection(7, $principal->toString(), 0, 'runtime-token');

        \Swoole\Coroutine\run(function () use ($runtime, $principal): void {
            $runtime->subscribe(7, $principal, true);
            foreach ([true, true, true, false, false] as $down) {
                $this->failRead = $this->failProjection = $down;
                $runtime->reconcile();
                $runtime->project();
            }
        });

        self::assertSame(
            [
                ['ERROR', 'Live authorization or revision read failed; the prior baseline is retained.', 1],
                ['ERROR', 'Live revision projection failed; committed changes remain pending.', 1],
                ['NOTICE', 'Live authorization and revision reads work again.', 3],
                ['NOTICE', 'Live revision projection works again.', 3],
            ],
            array_map(static fn (LogRecord $record): array => [$record->level->getName(), $record->message, $record->context['failures']], $records->getRecords()),
        );
    }

    public function testProgressAndFailuresRemainVisibleWithoutInventingCurrentBacklog(): void
    {
        $reader = $this->createStub(LiveSnapshotReader::class);
        $reader->method('read')->willReturnCallback(function (): LiveSnapshot {
            if ($this->failRead) {
                throw new \RuntimeException('Unavailable revision read.');
            }
            return new LiveSnapshot([LiveFamily::Catalog], str_repeat('a', 16), ['catalog:user:principal' => '1'], new LivePipelineHealth($this->pendingAge));
        });
        $projector = $this->createStub(LiveChangeProjector::class);
        $projector->method('project')->willReturnCallback(function (): int {
            if ($this->failProjection) {
                throw new \RuntimeException('Unavailable projection.');
            }
            return 0;
        });
        [$runtime, , $registry] = $this->runtime($reader, $projector);
        self::assertSame(0, $runtime->diagnostics()['read_error_count']);
        $principal = Uuid::v7();
        $registry->addConnection(7, $principal->toString(), 0, 'runtime-token');
        \Swoole\Coroutine\run(function () use ($runtime, $principal): void {
            $runtime->subscribe(7, $principal, true);
            $success = $runtime->diagnostics();
            self::assertSame(1, $success['active_subscriptions']);
            self::assertTrue($success['backlog_observed']);
            self::assertSame(42, $success['last_observed_oldest_pending_age_ms']);
            self::assertIsInt($success['last_successful_reconciliation_age_ms']);
            self::assertIsInt($success['max_subscription_read_age_ms']);
            $this->failRead = true;
            $runtime->reconcile();
            $runtime->project();
            $failure = $runtime->diagnostics();
            self::assertSame(1, $failure['read_error_count']);
            self::assertSame(1, $failure['projection_error_count']);
            self::assertNull($failure['last_successful_projection_check_age_ms']);
            self::assertSame(42, $failure['last_observed_oldest_pending_age_ms']);
            $this->failRead = $this->failProjection = false;
            $this->pendingAge = null;
            $runtime->project();
            $runtime->reconcile();
            $recovered = $runtime->diagnostics();
            self::assertIsInt($recovered['last_successful_projection_check_age_ms']);
            self::assertSame(1, $recovered['projection_error_count']);
            self::assertSame(1, $recovered['read_error_count']);
            self::assertTrue($recovered['backlog_observed']);
            self::assertNull($recovered['last_observed_oldest_pending_age_ms']);
            $runtime->stop();
            self::assertSame(0, $runtime->diagnostics()['active_subscriptions']);
        });
    }

    public function testProjectorEnabledTracksItsWorkerTimerLifecycle(): void
    {
        [$runtime] = $this->runtime($this->createStub(LiveSnapshotReader::class), $this->createStub(LiveChangeProjector::class));
        $server = $this->createStub(Server::class);
        \Swoole\Coroutine\run(static function () use ($runtime, $server): void {
            $runtime->onWorkerStarted(new WorkerStartedEvent($server, 0));
            self::assertTrue($runtime->diagnostics()['projector_enabled']);
            $runtime->stop();
            self::assertFalse($runtime->diagnostics()['projector_enabled']);
            $runtime->onWorkerStarted(new WorkerStartedEvent($server, 1));
            self::assertFalse($runtime->diagnostics()['projector_enabled']);
            $runtime->stop();
        });
    }

    public function testSenderDiagnosticsCountCoalescedPendingWorkAndOverloadCloses(): void
    {
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->method('getClientInfo')->willReturnCallback(function (): array {
            return ['send_queued_bytes' => $this->overloaded ? 65536 : 0];
        });
        $waiting = 0;
        $calls = 0;
        $server->method('push')->willReturnCallback(static function () use (&$waiting, &$calls): bool {
            if (++$calls === 1) {
                $waiting = Coroutine::getCid();
                Coroutine::suspend();
            }
            return true;
        });
        $sender = new LiveFrameSender(new NullLogger(), new CoWrapper(new ServicePoolContainer([]), new SwooleBridge()));
        $sender->setServer($server);
        $state = new LiveConnectionState(Uuid::v7(), true);
        $frame = $state->observe(new LiveSnapshot([LiveFamily::Catalog], str_repeat('a', 16), [], new LivePipelineHealth(null)))[0];
        \Swoole\Coroutine\run(function () use ($sender, $frame, &$waiting): void {
            $sender->send(7, $frame);
            $sender->send(7, $frame);
            $sender->send(7, $frame);
            try {
                self::assertSame(1, $sender->diagnostics()['pending_send_count']);
            } finally {
                Coroutine::resume($waiting);
            }
            self::assertSame(0, $sender->diagnostics()['pending_send_count']);
            $this->overloaded = true;
            $sender->send(7, $frame);
            self::assertSame(1, $sender->diagnostics()['slow_peer_close_count']);
            $sender->close(7, 1013, 'Live delivery unavailable');
            self::assertSame(1, $sender->diagnostics()['slow_peer_close_count']);
            $sender->close(7, 1008, 'Authorization ended');
            self::assertSame(1, $sender->diagnostics()['slow_peer_close_count']);
        });
    }

    /** @param array<string, int> $serverStats what Server::stats() answers in the worker */
    private function statsOperation(LiveUpdateRuntime $runtime, array $serverStats): DebugStatsOperation
    {
        $server = $this->createStub(Server::class);
        $server->port = 9501;
        $server->ports = [];
        $server->method('stats')->willReturn($serverStats);
        $configuration = $this->createStub(HttpServerConfiguration::class);
        $configuration->method('getServerSocket')->willReturn(new Socket('127.0.0.1', 9501));
        $httpServer = new HttpServer($configuration);
        $httpServer->attach($server);

        return new DebugStatsOperation(new SwoolePoolStatsProvider(new ServicePoolContainer([])), $runtime, $httpServer);
    }

    /** @return array{LiveUpdateRuntime, LiveFrameSender, WebSocketConnectionRegistry} */
    private function runtime(LiveSnapshotReader $reader, LiveChangeProjector $projector, LoggerInterface $logger = new NullLogger()): array
    {
        $pools = new ServicePoolContainer([]);
        $wrapper = new CoWrapper($pools, new SwooleBridge());
        $sender = new LiveFrameSender(new NullLogger(), $wrapper);
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->method('getClientInfo')->willReturn(['send_queued_bytes' => 0]);
        $server->method('push')->willReturn(true);
        $sender->setServer($server);
        $registry = WebSocketConnectionRegistry::create(32, 64);
        $drain = $this->createStub(ServerDrainStateInterface::class);
        $drain->method('isDraining')->willReturn(false);
        return [new LiveUpdateRuntime($reader, $projector, $registry, $sender, $logger, $wrapper, $drain, $pools), $sender, $registry];
    }
}

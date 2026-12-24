<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Infrastructure\Swoole;

use App\Session\Application\Port\PlaybackCoordinationInterface;
use App\Session\Application\Port\PlaybackOperation;
use App\Session\Infrastructure\Swoole\PlaybackCommandRelay;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Swoole\Event;
use Swoole\Timer;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as SwooleBridge;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class PlaybackCommandRelayTest extends TestCase
{
    private int $failuresLeft = 3;

    protected function tearDown(): void
    {
        Timer::clearAll();
        Event::wait();
    }

    public function testCommittedCommandsReplayWithoutClientPollingAndFailedPushRetries(): void
    {
        $owner = new Uuid();
        $incarnation = new Uuid()->toString();
        $media = [
            'kind' => 'video',
            'publicId' => new PublicId()->toString(),
            'viewing' => ['titleKind' => 'episode', 'titleId' => new PublicId()->toString()],
        ];
        $snapshot = ['revision' => 7, 'media' => $media, 'commands' => [['id' => new Uuid()->toString(), 'payload' => ['media' => $media]]]];
        $playback = $this->createMock(PlaybackCoordinationInterface::class);
        $requested = [];
        $playback->expects(self::exactly(2))->method('execute')->willReturnCallback(static function (...$arguments) use (&$requested, $snapshot): array {
            $requested[] = $arguments;
            return $snapshot;
        });
        $frames = [];
        $server = $this->createMock(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->expects(self::exactly(2))->method('push')->willReturnCallback(static function (int $fd, string $data) use (&$frames): bool {
            $frames[] = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            return count($frames) > 1;
        });
        $relay = $this->relay($playback, $server);
        $relay->bind(7, $owner, $incarnation, 'endpoint-secret');
        \Swoole\Coroutine\run(static function () use ($relay): void {
            $relay->tick();
            $relay->tick();
        });
        $relay->unbind(7);
        \Swoole\Coroutine\run($relay->tick(...));
        self::assertSame([$owner, PlaybackOperation::Snapshot, ['incarnationId' => $incarnation], 'endpoint-secret'], $requested[0]);
        self::assertSame($frames[0], $frames[1]);
        self::assertSame(['type' => 'session.snapshot', 'data' => $snapshot], $frames[1]);
        self::assertStringNotContainsString('endpoint-secret', json_encode($frames, JSON_THROW_ON_ERROR));
    }

    public function testEveryHttpWorkerOwnsOneTimerAndDrainingStopsReads(): void
    {
        $server = $this->createStub(Server::class);
        $server->taskworker = false;
        $playback = $this->createMock(PlaybackCoordinationInterface::class);
        $playback->expects(self::never())->method('execute');
        $relay = $this->relay($playback, $server, true);
        $relay->bind(1, new Uuid());
        $relay->onWorkerStarted(new WorkerStartedEvent($server, 2));
        $relay->onWorkerStarted(new WorkerStartedEvent($server, 2));
        self::assertSame(1, Timer::stats()['num']);
        \Swoole\Coroutine\run(static function () use ($relay, $server): void {
            $relay->tick();
            $relay->onWorkerStopped(new WorkerStoppedEvent($server, 2));
        });
        $relay->stop();
        self::assertSame(0, Timer::stats()['num']);

    }

    public function testReplacementBindingCannotReceiveOrRecordPreviousOwnersSnapshot(): void
    {
        $first = new Uuid();
        $replacement = new Uuid();
        $playback = $this->createMock(PlaybackCoordinationInterface::class);
        $server = $this->createMock(Server::class);
        $server->expects(self::never())->method('push');
        $relay = $this->relay($playback, $server);
        $playback->expects(self::once())->method('execute')->willReturnCallback(static function () use ($relay, $replacement): array {
            $relay->unbind(7);
            $relay->bind(7, $replacement);
            return ['revision' => 7, 'commands' => []];
        });
        $relay->bind(7, $first, new Uuid()->toString(), 'old-secret');
        \Swoole\Coroutine\run($relay->tick(...));
    }

    public function testAConnectionThatKeepsFailingBesideAWorkingOneIsLoggedOnceUntilItWorksAgain(): void
    {
        $broken = new Uuid();
        $playback = $this->createStub(PlaybackCoordinationInterface::class);
        $playback->method('execute')->willReturnCallback(function (Uuid $owner) use ($broken): array {
            return $owner->equals($broken) && $this->failuresLeft-- > 0 ? throw new \RuntimeException('Database gone.') : ['revision' => 7, 'commands' => []];
        });
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->method('push')->willReturn(true);
        $records = new TestHandler();
        $relay = $this->relay($playback, $server, logger: new Logger('test', [$records]));
        $relay->bind(1, $broken);
        $relay->bind(2, new Uuid());

        \Swoole\Coroutine\run(static function () use ($relay): void {
            foreach (range(1, 5) as $_) {
                $relay->tick();
            }
        });

        self::assertSame(
            [['ERROR', 1], ['NOTICE', 3]],
            array_map(static fn (LogRecord $record): array => [$record->level->getName(), $record->context['failures']], $records->getRecords()),
        );
    }

    public function testTaskWorkerStartsNoReplayTimer(): void
    {
        $server = $this->createStub(Server::class);
        $server->taskworker = true;
        $relay = $this->relay($this->createStub(PlaybackCoordinationInterface::class), $server);
        $relay->onWorkerStarted(new WorkerStartedEvent($server, 2));
        self::assertSame(0, Timer::stats()['num']);
    }

    private function relay(PlaybackCoordinationInterface $playback, Server $server, bool $draining = false, LoggerInterface $logger = new NullLogger()): PlaybackCommandRelay
    {
        $pusher = new WebSocketPusher(WebSocketConnectionRegistry::create(32, 64), new JsonEncoder());
        $pusher->setServer($server);
        $drain = $this->createStub(ServerDrainStateInterface::class);
        $drain->method('isDraining')->willReturn($draining);
        return new PlaybackCommandRelay($playback, $pusher, new CoWrapper(new ServicePoolContainer([]), new SwooleBridge()), $drain, $logger);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\Swoole;

use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionView;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Infrastructure\Swoole\DiscMenuPushRelay;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Swoole\Event;
use Swoole\Timer;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as SwooleBridge;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class DiscMenuPushRelayTest extends TestCase
{
    private Uuid $owner;
    private Uuid $player;
    private Uuid $session;

    /** @var array<string, DiscMenuSessionView> the stored sessions by ID */
    private array $stored = [];

    /** @var list<array<string, array{owner: Uuid, client: Uuid, revision: int}>> */
    private array $watchReads = [];

    /** @var list<array{int, array<string, mixed>}> */
    private array $frames = [];

    /** @var list<int> connections whose push fails */
    private array $closed = [];

    /** Whether reading the watched sessions fails, as it does while the database is down. */
    private bool $failing = false;

    protected function setUp(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded.');
        }
        $this->owner = Uuid::v7();
        $this->player = Uuid::v7();
        $this->session = Uuid::v7();
        $this->store(DiscMenuStatus::Preparing, 0);
    }

    protected function tearDown(): void
    {
        Timer::clearAll();
        Event::wait();
    }

    public function testAWatchPushesTheCurrentSessionOnlyToItsOwnPlayer(): void
    {
        $relay = $this->relay();

        self::assertFalse($relay->watch(4, $this->owner, $this->session->toString(), Uuid::v7()->toString()), 'Another player of the same member.');
        self::assertFalse($relay->watch(4, Uuid::v7(), $this->session->toString(), $this->player->toString()), 'Another member.');
        self::assertFalse($relay->watch(4, $this->owner, 'not-a-session', $this->player->toString()));
        self::assertFalse($relay->watch(4, $this->owner, $this->session->toString(), 'not-a-player'));
        self::assertSame([], $this->frames);

        self::assertTrue($relay->watch(4, $this->owner, $this->session->toString(), $this->player->toString()));

        self::assertSame([[4, ['type' => 'disc_menu.state', 'data' => $this->stored[$this->session->toString()]->toArray()]]], $this->frames);
    }

    public function testEachTickPushesOnlyNewerRevisionsAndStopsAfterAFinalOne(): void
    {
        $relay = $this->relay();
        $relay->watch(4, $this->owner, $this->session->toString(), $this->player->toString());
        $relay->watch(5, $this->owner, $this->session->toString(), $this->player->toString());
        $this->frames = [];

        $this->tick($relay);
        $this->store(DiscMenuStatus::Menu, 1);
        $this->tick($relay);
        $this->tick($relay);
        $this->store(DiscMenuStatus::Closed, 2);
        $this->tick($relay);
        $this->store(DiscMenuStatus::Closed, 3);
        $this->tick($relay);

        self::assertSame(
            [[4, 'menu', 1], [5, 'menu', 1], [4, 'closed', 2], [5, 'closed', 2]],
            array_map(static fn (array $frame): array => [$frame[0], $frame[1]['data']['status'], $frame[1]['data']['revision']], $this->frames),
        );
        self::assertSame([0, 0, 1, 1], array_map(fn (array $watched): int => $watched[$this->session->toString()]['revision'], $this->watchReads));
        self::assertCount(4, $this->watchReads, 'No read runs once no connection watches a session.');
    }

    public function testAConnectionThatCannotTakeAPushOrUnwatchesIsDropped(): void
    {
        $relay = $this->relay();
        $relay->watch(4, $this->owner, $this->session->toString(), $this->player->toString());
        $relay->watch(5, $this->owner, $this->session->toString(), $this->player->toString());
        $relay->watch(6, $this->owner, $this->session->toString(), $this->player->toString());
        $this->frames = [];
        $this->closed = [5];
        $relay->unwatch(6, $this->session->toString());

        $this->store(DiscMenuStatus::Menu, 1);
        $this->tick($relay);
        $this->closed = [];
        $this->store(DiscMenuStatus::Menu, 2);
        $this->tick($relay);
        $relay->unwatch(4);
        $this->store(DiscMenuStatus::Menu, 3);
        $this->tick($relay);

        self::assertSame([[4, 1], [4, 2]], array_map(static fn (array $frame): array => [$frame[0], $frame[1]['data']['revision']], $this->frames));
        self::assertCount(2, $this->watchReads);
    }

    public function testAFailingReadBacksOffAndLogsOncePerRunOfFailures(): void
    {
        $logger = new BufferingLogger();
        $relay = $this->relay(logger: $logger);
        $relay->watch(4, $this->owner, $this->session->toString(), $this->player->toString());
        $this->failing = true;

        $this->ticks($relay, 16);

        self::assertCount(4, $this->watchReads, 'Reads at ticks 1, 3, 6 and 11: the wait doubles after each failure.');
        self::assertSame(['error'], array_column($logger->cleanLogs(), 0));

        $this->failing = false;
        $this->ticks($relay, 4);

        self::assertCount(5, $this->watchReads, 'The eight ticks put off at tick 11 run out before the next read.');
        $recovery = $logger->cleanLogs();
        self::assertSame(['info'], array_column($recovery, 0));
        self::assertSame(4, $recovery[0][2]['failures']);

        $this->ticks($relay, 2);
        $this->failing = true;
        $this->ticks($relay, 3);

        self::assertCount(9, $this->watchReads, 'A success resets the wait, so a new failure waits one tick again.');
        self::assertSame(['error'], array_column($logger->cleanLogs(), 0));
    }

    public function testDrainingStopsTheReadsAndEveryHttpWorkerOwnsOneTimer(): void
    {
        $server = $this->server();
        $server->taskworker = false;
        $relay = $this->relay($server, draining: true);
        $relay->watch(4, $this->owner, $this->session->toString(), $this->player->toString());
        $this->store(DiscMenuStatus::Menu, 1);

        $relay->onWorkerStarted(new WorkerStartedEvent($server, 1));
        $relay->onWorkerStarted(new WorkerStartedEvent($server, 1));
        self::assertSame(1, Timer::stats()['num']);
        \Swoole\Coroutine\run(static function () use ($relay): void {
            $relay->tick();
            $relay->stop();
        });
        $relay->stop();

        self::assertSame(0, Timer::stats()['num']);
        self::assertSame([], $this->watchReads);
        self::assertCount(1, $this->frames, 'Only the watch itself pushed.');
    }

    private function store(DiscMenuStatus $status, int $revision): void
    {
        $this->stored[$this->session->toString()] = new DiscMenuSessionView(
            $this->session,
            $this->owner,
            $this->player,
            new PublicId(),
            $status,
            $revision,
            new DiscMenuState(),
        );
    }

    private function tick(DiscMenuPushRelay $relay): void
    {
        \Swoole\Coroutine\run($relay->tick(...));
    }

    private function ticks(DiscMenuPushRelay $relay, int $count): void
    {
        for ($tick = 0; $tick < $count; ++$tick) {
            $this->tick($relay);
        }
    }

    private function relay(?Server $server = null, bool $draining = false, LoggerInterface $logger = new NullLogger()): DiscMenuPushRelay
    {
        $sessions = $this->createStub(DiscMenuSessionStoreInterface::class);
        $sessions->method('read')->willReturnCallback(function (Uuid $id, Uuid $owner, Uuid $client): ?DiscMenuSessionView {
            $view = $this->stored[$id->toString()] ?? null;

            return $view !== null && $view->ownerId->equals($owner) && $view->clientId->equals($client) ? $view : null;
        });
        $sessions->method('changedSince')->willReturnCallback(function (array $watched): array {
            $this->watchReads[] = $watched;
            if ($this->failing) {
                throw new RuntimeException('The database is unavailable.');
            }

            return array_values(array_filter(
                $this->stored,
                static fn (DiscMenuSessionView $view): bool => isset($watched[$view->id->toString()])
                    && $view->revision > $watched[$view->id->toString()]['revision'],
            ));
        });
        $pusher = new WebSocketPusher(WebSocketConnectionRegistry::create(32, 64), new JsonEncoder());
        $pusher->setServer($server ?? $this->server());
        $drain = $this->createStub(ServerDrainStateInterface::class);
        $drain->method('isDraining')->willReturn($draining);
        $pools = new ServicePoolContainer([]);

        return new DiscMenuPushRelay($sessions, $pusher, new CoWrapper($pools, new SwooleBridge()), $drain, $pools, $logger);
    }

    private function server(): Server
    {
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturnCallback(fn (int $fd): bool => !in_array($fd, $this->closed, true));
        $server->method('push')->willReturnCallback(function (int $fd, string $data): bool {
            $this->frames[] = [$fd, json_decode($data, true, flags: JSON_THROW_ON_ERROR)];

            return true;
        });

        return $server;
    }
}

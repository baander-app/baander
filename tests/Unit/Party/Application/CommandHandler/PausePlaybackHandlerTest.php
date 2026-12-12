<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\PausePlaybackCommand;
use App\Party\Application\CommandHandler\PausePlaybackHandler;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\PlaybackStateChanged;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class PausePlaybackHandlerTest extends TestCase
{
    private PartySessionPortInterface&MockObject $sessionPort;
    private PausePlaybackHandler $handler;

    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->sessionPort = $this->createMock(PartySessionPortInterface::class);
        $eventDispatcher = $this->createStub(EventDispatcherInterface::class);
        $this->dispatched = [];
        $eventDispatcher->method('dispatch')->willReturnCallback(function (object $e): object {
            $this->dispatched[] = $e;

            return $e;
        });
        $this->handler = new PausePlaybackHandler($this->sessionPort, $eventDispatcher);
    }

    public function testHostPauseBroadcastsThePausedStateHeldWhereItStopped(): void
    {
        $hostUserId = Uuid::v4();
        $session = SyncedPartySession::create($hostUserId, PartyKind::WatchParty);
        $session->startPlayback(30.0);
        $this->portPausesPlaybackOn($session);

        ($this->handler)(new PausePlaybackCommand($session->getId(), $hostUserId));

        // The broadcast is the only event: a party steers no transcode job.
        self::assertCount(1, $this->dispatched);
        $broadcast = $this->dispatched[0];
        self::assertInstanceOf(PlaybackStateChanged::class, $broadcast);
        self::assertTrue($broadcast->getSessionId()->equals($session->getId()));
        self::assertSame($session->getPublicId()->toString(), $broadcast->getSessionPublicId()->toString());
        self::assertSame(PlaybackState::Paused, $broadcast->getPlaybackState());
        // Paused a moment after starting at 30 seconds.
        self::assertEqualsWithDelta(30.0, $broadcast->getAnchorPosition(), 1.0);
        self::assertGreaterThanOrEqual(30.0, $broadcast->getAnchorPosition());
        self::assertSame($broadcast->getAnchorPosition(), $broadcast->getCurrentPosition(), 'A paused position does not move.');
        self::assertSame($session->getUpdatedAt(), $broadcast->getUpdatedAt());
    }

    public function testNoOpWhenSessionNotFound(): void
    {
        $this->sessionPort->method('findByUuid')->willReturn(null);
        $this->sessionPort->expects($this->never())->method('pausePlayback');

        ($this->handler)(new PausePlaybackCommand(Uuid::v4(), Uuid::v4()));

        self::assertSame([], $this->dispatched);
    }

    public function testAnotherUsersPauseChangesAndBroadcastsNothing(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->startPlayback(30.0);

        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->never())->method('pausePlayback');

        ($this->handler)(new PausePlaybackCommand($session->getId(), Uuid::v4()));

        self::assertSame([], $this->dispatched);
        self::assertSame(PlaybackState::Playing, $session->getPlaybackState());
    }

    /** The port changes the same session the handler reads back afterwards. */
    private function portPausesPlaybackOn(SyncedPartySession $session): void
    {
        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->once())
            ->method('pausePlayback')
            ->with($session->getId())
            ->willReturnCallback(static fn () => $session->pausePlayback());
    }
}

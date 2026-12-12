<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\SeekPlaybackCommand;
use App\Party\Application\CommandHandler\SeekPlaybackHandler;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\PlaybackStateChanged;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class SeekPlaybackHandlerTest extends TestCase
{
    private PartySessionPortInterface&MockObject $sessionPort;
    private SeekPlaybackHandler $handler;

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
        $this->handler = new SeekPlaybackHandler($this->sessionPort, $eventDispatcher);
    }

    public function testHostSeekBroadcastsTheNewPosition(): void
    {
        $hostUserId = Uuid::v4();
        $session = SyncedPartySession::create($hostUserId, PartyKind::WatchParty);
        $this->portSeeksOn($session, 120.0);

        ($this->handler)(new SeekPlaybackCommand($session->getId(), $hostUserId, 120.0));

        // The broadcast is the only event: a party steers no transcode job.
        self::assertCount(1, $this->dispatched);
        $this->assertBroadcast($this->dispatched[0], $session, PlaybackState::Stopped, 120.0);
    }

    public function testASeekWhilePlayingKeepsThePartyPlayingFromTheNewPosition(): void
    {
        $hostUserId = Uuid::v4();
        $session = SyncedPartySession::create($hostUserId, PartyKind::WatchParty);
        $session->startPlayback(10.0);
        $this->portSeeksOn($session, 120.0);

        ($this->handler)(new SeekPlaybackCommand($session->getId(), $hostUserId, 120.0));

        self::assertCount(1, $this->dispatched);
        $this->assertBroadcast($this->dispatched[0], $session, PlaybackState::Playing, 120.0);
    }

    public function testNoOpWhenSessionNotFound(): void
    {
        $this->sessionPort->method('findByUuid')->willReturn(null);
        $this->sessionPort->expects($this->never())->method('seekTo');

        ($this->handler)(new SeekPlaybackCommand(Uuid::v4(), Uuid::v4(), 50.0));

        self::assertSame([], $this->dispatched);
    }

    public function testAnotherUsersSeekChangesAndBroadcastsNothing(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->never())->method('seekTo');

        ($this->handler)(new SeekPlaybackCommand($session->getId(), Uuid::v4(), 50.0));

        self::assertSame([], $this->dispatched);
    }

    public function testDefaultPositionIsZero(): void
    {
        $hostUserId = Uuid::v4();
        $session = SyncedPartySession::create($hostUserId, PartyKind::WatchParty);
        $this->portSeeksOn($session, 0.0);

        ($this->handler)(new SeekPlaybackCommand($session->getId(), $hostUserId));

        self::assertCount(1, $this->dispatched);
        $this->assertBroadcast($this->dispatched[0], $session, PlaybackState::Stopped, 0.0);
    }

    /** The port changes the same session the handler reads back afterwards. */
    private function portSeeksOn(SyncedPartySession $session, float $position): void
    {
        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->once())
            ->method('seekTo')
            ->with($session->getId(), $position)
            ->willReturnCallback(static fn (Uuid $id, float $to) => $session->seekTo($to));
    }

    /** A seek keeps the play state and moves the timeline's anchor to the new position. */
    private function assertBroadcast(object $event, SyncedPartySession $session, PlaybackState $state, float $position): void
    {
        self::assertInstanceOf(PlaybackStateChanged::class, $event);
        self::assertTrue($event->getSessionId()->equals($session->getId()));
        self::assertSame($session->getPublicId()->toString(), $event->getSessionPublicId()->toString());
        self::assertSame($state, $event->getPlaybackState());
        self::assertSame($position, $event->getAnchorPosition());
        self::assertEqualsWithDelta($position, $event->getCurrentPosition(), 1.0);
        self::assertSame($session->getUpdatedAt(), $event->getUpdatedAt());
    }
}

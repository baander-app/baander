<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\StartPlaybackCommand;
use App\Party\Application\CommandHandler\StartPlaybackHandler;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\PlaybackStateChanged;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class StartPlaybackHandlerTest extends TestCase
{
    private PartySessionPortInterface&MockObject $sessionPort;
    private StartPlaybackHandler $handler;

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
        $this->handler = new StartPlaybackHandler($this->sessionPort, $eventDispatcher);
    }

    public function testHostStartBroadcastsThePlayingStateAtThatPosition(): void
    {
        $hostUserId = Uuid::v4();
        $session = SyncedPartySession::create($hostUserId, PartyKind::WatchParty);
        $this->portStartsPlaybackOn($session, 100.0);

        ($this->handler)(new StartPlaybackCommand($session->getId(), $hostUserId, 100.0));

        // The broadcast is the only event: a party steers no transcode job.
        self::assertCount(1, $this->dispatched);
        $this->assertBroadcast($this->dispatched[0], $session, PlaybackState::Playing, 100.0);
    }

    public function testHostStartWithoutPositionResumesWhereThePartyPaused(): void
    {
        $hostUserId = Uuid::v4();
        $session = SyncedPartySession::create($hostUserId, PartyKind::WatchParty);
        $session->startPlayback(40.0);
        $session->pausePlayback();
        $this->portStartsPlaybackOn($session, null);

        ($this->handler)(new StartPlaybackCommand($session->getId(), $hostUserId));

        self::assertCount(1, $this->dispatched);
        $broadcast = $this->dispatched[0];
        self::assertInstanceOf(PlaybackStateChanged::class, $broadcast);
        self::assertSame(PlaybackState::Playing, $broadcast->getPlaybackState());
        // Paused a moment after starting at 40 seconds, so it resumes there, a moment later.
        self::assertEqualsWithDelta(40.0, $broadcast->getAnchorPosition(), 1.0);
        self::assertGreaterThanOrEqual(40.0, $broadcast->getAnchorPosition());
    }

    public function testNoOpWhenSessionNotFound(): void
    {
        $this->sessionPort->method('findByUuid')->willReturn(null);
        $this->sessionPort->expects($this->never())->method('startPlayback');

        ($this->handler)(new StartPlaybackCommand(Uuid::v4(), Uuid::v4(), 50.0));

        self::assertSame([], $this->dispatched);
    }

    public function testAnotherUsersStartChangesAndBroadcastsNothing(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->never())->method('startPlayback');

        ($this->handler)(new StartPlaybackCommand($session->getId(), Uuid::v4(), 50.0));

        self::assertSame([], $this->dispatched);
    }

    public function testAPartyWhoseHostIsGoneTakesNobodysStart(): void
    {
        $formerHostUserId = Uuid::v4();
        $state = SyncedPartySession::create($formerHostUserId, PartyKind::WatchParty)->getState();
        // The host's account was deleted: its foreign key set the host to null.
        $state->hostUserId = null;
        $session = SyncedPartySession::reconstitute($state);

        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->never())->method('startPlayback');

        ($this->handler)(new StartPlaybackCommand($session->getId(), $formerHostUserId, 50.0));

        self::assertSame([], $this->dispatched);
    }

    public function testOnceTheHostRoleMovesOnlyTheNewHostsStartApplies(): void
    {
        $formerHostUserId = Uuid::v4();
        $newHostUserId = Uuid::v4();
        $session = SyncedPartySession::create($formerHostUserId, PartyKind::WatchParty);
        $session->transferHost($newHostUserId);
        $this->portStartsPlaybackOn($session, 15.0);

        ($this->handler)(new StartPlaybackCommand($session->getId(), $formerHostUserId, 99.0));
        ($this->handler)(new StartPlaybackCommand($session->getId(), $newHostUserId, 15.0));

        // The port saw one start, at the new host's position, and only that start was broadcast.
        self::assertCount(1, $this->dispatched);
        $this->assertBroadcast($this->dispatched[0], $session, PlaybackState::Playing, 15.0);
    }

    /** The port changes the same session the handler reads back afterwards. */
    private function portStartsPlaybackOn(SyncedPartySession $session, ?float $position): void
    {
        $this->sessionPort->method('findByUuid')->willReturn($session);
        $this->sessionPort->expects($this->once())
            ->method('startPlayback')
            ->with($session->getId(), $position)
            ->willReturnCallback(static fn (Uuid $id, ?float $at = null) => $session->startPlayback($at));
    }

    private function assertBroadcast(object $event, SyncedPartySession $session, PlaybackState $state, float $anchorPosition): void
    {
        self::assertInstanceOf(PlaybackStateChanged::class, $event);
        self::assertTrue($event->getSessionId()->equals($session->getId()));
        self::assertSame($session->getPublicId()->toString(), $event->getSessionPublicId()->toString());
        self::assertSame($state, $event->getPlaybackState());
        self::assertSame($anchorPosition, $event->getAnchorPosition());
        self::assertEqualsWithDelta($anchorPosition, $event->getCurrentPosition(), 1.0);
        self::assertSame($session->getUpdatedAt(), $event->getUpdatedAt());
    }
}

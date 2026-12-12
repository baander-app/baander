<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain\Model;

use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Async;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SyncedPartySessionTest extends TestCase
{
    /** @return iterable<string, array{PartyKind}> */
    public static function kinds(): iterable
    {
        yield 'watch party' => [PartyKind::WatchParty];
        yield 'jam' => [PartyKind::Jam];
    }

    #[DataProvider('kinds')]
    public function testANewPartyHasItsKindAndHostAndAStoppedTimelineWithoutAnItem(PartyKind $kind): void
    {
        $host = Uuid::v4();

        $session = SyncedPartySession::create($host, $kind, 6);

        self::assertSame($kind, $session->getKind());
        self::assertTrue($session->isHostedBy($host));
        self::assertSame(6, $session->getMaxMembers());
        self::assertNull($session->getCurrentItemId());
        self::assertSame(PlaybackState::Stopped, $session->getPlaybackState());
        self::assertSame(0.0, $session->getAnchorPosition());
        self::assertNull($session->getAnchorAt());
        self::assertSame(0, $session->getRevision());
        self::assertNull($session->getStateDeadlineKind());
        self::assertNull($session->getDeadlineAt());
        self::assertFalse($session->isControlShared());
        self::assertFalse($session->waitsForEveryone());
        self::assertTrue($session->isActive());
    }

    public function testAPartyNeedsRoomForAGuest(): void
    {
        $this->expectException(InvalidArgumentException::class);

        SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty, 1);
    }

    public function testCueingAnItemMakesItCurrentAndStoppedAtItsStart(): void
    {
        $session = $this->playingSince(40.0, 10.0);
        $item = PartyItem::queue($session, MediaKind::Video, Uuid::v4(), Uuid::v4(), 1);

        $session->cue($item);

        self::assertTrue($item->getId()->equals($session->getCurrentItemId()));
        self::assertSame(PlaybackState::Stopped, $session->getPlaybackState());
        self::assertSame(0.0, $session->getCurrentPosition());
        self::assertNull($session->getAnchorAt());
    }

    public function testAnItemOfAnotherPartyCannotBeCued(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $elsewhere = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->expectException(InvalidArgumentException::class);

        $session->cue(PartyItem::queue($elsewhere, MediaKind::Video, Uuid::v4(), Uuid::v4(), 0));
    }

    public function testStartingAnchorsTheTimelineAtThePositionNow(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $before = new DateTimeImmutable();

        $session->startPlayback(12.5);

        self::assertSame(PlaybackState::Playing, $session->getPlaybackState());
        self::assertSame(12.5, $session->getAnchorPosition());
        self::assertNotNull($session->getAnchorAt());
        self::assertGreaterThanOrEqual($before, $session->getAnchorAt());
    }

    public function testThePositionAdvancesWithSubSecondPrecisionWhilePlaying(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->startPlayback(0.0);

        Async::sleep(0.15);

        // Whole-second arithmetic would still report 0.0 here.
        self::assertGreaterThan(0.10, $session->getCurrentPosition());
        self::assertLessThan(0.30, $session->getCurrentPosition());
    }

    public function testPausingAnchorsTheTimelineWhereItHadReached(): void
    {
        $session = $this->playingSince(50.0, 30.0);

        $session->pausePlayback();

        self::assertSame(PlaybackState::Paused, $session->getPlaybackState());
        self::assertEqualsWithDelta(80.0, $session->getAnchorPosition(), 0.5);
        self::assertSame($session->getAnchorPosition(), $session->getCurrentPosition());
    }

    public function testPausingAPausedPartyChangesNothing(): void
    {
        $session = $this->playingSince(50.0, 30.0);
        $session->pausePlayback();
        $anchor = $session->getAnchorPosition();
        $anchorAt = $session->getAnchorAt();

        $session->pausePlayback();

        self::assertSame($anchor, $session->getAnchorPosition());
        self::assertSame($anchorAt, $session->getAnchorAt());
    }

    public function testAStoppedPartyCannotBePaused(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->expectException(RuntimeException::class);

        $session->pausePlayback();
    }

    public function testStartingWithoutAPositionResumesWherePlaybackIs(): void
    {
        $session = $this->playingSince(50.0, 30.0);

        $session->startPlayback();

        self::assertEqualsWithDelta(80.0, $session->getCurrentPosition(), 0.5, 'A second play does not rewind to the last anchor.');

        $session->pausePlayback();
        $paused = $session->getAnchorPosition();
        $session->startPlayback();

        self::assertEqualsWithDelta($paused, $session->getAnchorPosition(), 0.01, 'A play after a pause resumes at the paused position.');
    }

    public function testSeekingKeepsThePlayStateAndAnchorsAtTheTarget(): void
    {
        $session = $this->playingSince(50.0, 30.0);

        $session->seekTo(120.0);

        self::assertSame(PlaybackState::Playing, $session->getPlaybackState());
        self::assertSame(120.0, $session->getAnchorPosition());
        self::assertEqualsWithDelta(120.0, $session->getCurrentPosition(), 0.5);

        $session->pausePlayback();
        $session->seekTo(30.0);

        self::assertSame(PlaybackState::Paused, $session->getPlaybackState());
        self::assertSame(30.0, $session->getCurrentPosition());
    }

    public function testSeekingBeforeTheStartIsRefused(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->expectException(InvalidArgumentException::class);

        $session->seekTo(-1.0);
    }

    public function testEndingStopsTheTimelineAndClearsEveryDeadline(): void
    {
        $now = new DateTimeImmutable();
        $session = SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: Uuid::v4(),
            publicId: new PublicId(),
            kind: PartyKind::WatchParty,
            hostUserId: Uuid::v4(),
            maxMembers: 5,
            playState: PlaybackState::Playing,
            anchorPosition: 10.0,
            anchorAt: $now,
            stateDeadlineKind: DeadlineKind::Countdown,
            stateDeadlineAt: $now->modify('+5 seconds'),
            deadlineAt: $now->modify('+5 seconds'),
            createdAt: $now,
            updatedAt: $now,
        ));

        $session->endSession();

        self::assertFalse($session->isActive());
        self::assertNotNull($session->getEndedAt());
        self::assertSame(PlaybackState::Stopped, $session->getPlaybackState());
        self::assertNull($session->getStateDeadlineKind());
        self::assertNull($session->getStateDeadlineAt());
        self::assertNull($session->getDeadlineAt());
    }

    public function testTheHostRolePassesToAnotherUser(): void
    {
        $host = Uuid::v4();
        $successor = Uuid::v4();
        $session = SyncedPartySession::create($host, PartyKind::Jam);

        $session->transferHost($successor);

        self::assertTrue($session->isHostedBy($successor));
        self::assertFalse($session->isHostedBy($host));
        self::assertSame(MemberRole::Host, $session->roleOf($successor));
        self::assertSame(MemberRole::Member, $session->roleOf($host));
    }

    public function testAPartyWhoseHostIsGoneIsHostedByNobody(): void
    {
        $session = $this->playingSince(0.0, 0.0, host: null);

        self::assertNull($session->getHostUserId());
        self::assertFalse($session->isHostedBy(Uuid::v4()));
        self::assertSame(MemberRole::Member, $session->roleOf(Uuid::v4()));
    }

    /** A watch party playing from the given position since the given seconds ago. */
    private function playingSince(float $position, float $secondsAgo, ?Uuid $host = new Uuid()): SyncedPartySession
    {
        $now = new DateTimeImmutable();

        return SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: Uuid::v4(),
            publicId: new PublicId(),
            kind: PartyKind::WatchParty,
            hostUserId: $host,
            maxMembers: 5,
            playState: PlaybackState::Playing,
            anchorPosition: $position,
            anchorAt: $now->modify(sprintf('-%d seconds', (int) $secondsAgo)),
            createdAt: $now,
            updatedAt: $now,
        ));
    }
}

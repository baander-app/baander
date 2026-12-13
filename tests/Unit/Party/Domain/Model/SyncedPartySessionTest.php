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
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
        $at = self::at(100.0);

        $session->cue($item, $at);

        self::assertTrue($item->getId()->equals($session->getCurrentItemId()));
        self::assertSame(PlaybackState::Stopped, $session->getPlaybackState());
        self::assertSame(0.0, $session->positionAt(self::at(130.0)));
        self::assertEquals($at, $session->getAnchorAt());
    }

    public function testAnItemOfAnotherPartyCannotBeCued(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $elsewhere = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->expectException(InvalidArgumentException::class);

        $session->cue(PartyItem::queue($elsewhere, MediaKind::Video, Uuid::v4(), Uuid::v4(), 0));
    }

    public function testPlayingAnchorsTheTimelineAtThePositionAndInstant(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $session->play(self::at(5.0), 12.5);

        self::assertSame(PlaybackState::Playing, $session->getPlaybackState());
        self::assertSame(12.5, $session->getAnchorPosition());
        self::assertEquals(self::at(5.0), $session->getAnchorAt());
    }

    public function testThePositionAdvancesWithSubSecondPrecisionWhilePlaying(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->play(self::at(5.0), 0.0);

        // Whole-second arithmetic would report 0.0 here.
        self::assertEqualsWithDelta(0.15, $session->positionAt(self::at(5.15)), 0.000_01);
    }

    public function testPausingAnchorsTheTimelineWhereItHadReached(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->play(self::at(0.0), 50.0);

        $session->pause(self::at(30.0));

        self::assertSame(PlaybackState::Paused, $session->getPlaybackState());
        self::assertSame(80.0, $session->getAnchorPosition());
        self::assertSame(80.0, $session->positionAt(self::at(90.0)), 'A paused timeline stands still.');
    }

    public function testPausingAPausedPartyKeepsItsPosition(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->play(self::at(0.0), 50.0);
        $session->pause(self::at(30.0));

        $session->pause(self::at(60.0));

        self::assertSame(PlaybackState::Paused, $session->getPlaybackState());
        self::assertSame(80.0, $session->getAnchorPosition());
    }

    public function testPlayingWithoutAPositionResumesWhereTheTimelineStands(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->play(self::at(0.0), 50.0);

        $session->play(self::at(30.0));

        self::assertSame(80.0, $session->getAnchorPosition(), 'A second play does not rewind to the last anchor.');

        $session->pause(self::at(40.0));
        $session->play(self::at(100.0));

        self::assertSame(90.0, $session->getAnchorPosition(), 'A play after a pause resumes at the paused position.');
        self::assertSame(95.0, $session->positionAt(self::at(105.0)));
    }

    public function testSeekingKeepsThePlayStateAndAnchorsAtTheTarget(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->play(self::at(0.0), 50.0);

        $session->seek(120.0, self::at(30.0));

        self::assertSame(PlaybackState::Playing, $session->getPlaybackState());
        self::assertSame(122.0, $session->positionAt(self::at(32.0)));

        $session->pause(self::at(40.0));
        $session->seek(30.0, self::at(50.0));

        self::assertSame(PlaybackState::Paused, $session->getPlaybackState());
        self::assertSame(30.0, $session->positionAt(self::at(70.0)));
    }

    public function testStoppingHoldsTheTimelineAtThePosition(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $session->play(self::at(0.0), 0.0);

        $session->stop(100.0, self::at(100.0));

        self::assertSame(PlaybackState::Stopped, $session->getPlaybackState());
        self::assertSame(100.0, $session->positionAt(self::at(160.0)));
    }

    public function testSeekingBeforeTheStartIsRefused(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->expectException(InvalidArgumentException::class);

        $session->seek(-1.0, self::at(0.0));
    }

    public function testANonFinitePositionIsRefused(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);

        $this->expectException(InvalidArgumentException::class);

        $session->play(self::at(0.0), INF);
    }

    public function testTheRevisionCountsAcceptedChangesAndTheSettingsHoldTheirValues(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::Jam);

        $session->advanceRevision();
        $session->advanceRevision();
        $session->shareControl(true);
        $session->setWaitForEveryone(true);

        self::assertSame(2, $session->getRevision());
        self::assertTrue($session->isControlShared());
        self::assertTrue($session->waitsForEveryone());
    }

    public function testAStateDeadlineIsScheduledAndCleared(): void
    {
        $session = SyncedPartySession::create(Uuid::v4(), PartyKind::Jam);

        $session->scheduleStateDeadline(DeadlineKind::Hold, self::at(30.0));

        self::assertSame(DeadlineKind::Hold, $session->getStateDeadlineKind());
        self::assertEquals(self::at(30.0), $session->getStateDeadlineAt());

        $session->clearStateDeadline();

        self::assertNull($session->getStateDeadlineKind());
        self::assertNull($session->getStateDeadlineAt());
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

        $session->endSession(self::at(10.0));
        $session->endSession(self::at(20.0));

        self::assertFalse($session->isActive());
        self::assertEquals(self::at(10.0), $session->getEndedAt(), 'A party keeps the instant it first ended.');
        self::assertSame(PlaybackState::Stopped, $session->getPlaybackState());
        self::assertNull($session->getStateDeadlineKind());
        self::assertNull($session->getStateDeadlineAt());
        self::assertNull($session->getDeadlineAt());
    }

    public function testAPartyKeepsWhetherAnAdministratorEndedItWhenItFirstEnded(): void
    {
        $byAdministrator = SyncedPartySession::create(Uuid::v4(), PartyKind::Jam);
        $byHost = SyncedPartySession::create(Uuid::v4(), PartyKind::Jam);
        self::assertFalse($byAdministrator->wasEndedByAdministrator());

        $byAdministrator->endSession(self::at(10.0), byAdministrator: true);
        $byAdministrator->endSession(self::at(20.0));
        $byHost->endSession(self::at(10.0));
        $byHost->endSession(self::at(20.0), byAdministrator: true);

        self::assertTrue($byAdministrator->wasEndedByAdministrator());
        self::assertFalse($byHost->wasEndedByAdministrator(), 'An administrator\'s end of an ended party changes nothing.');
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

    public function testAPartyWhoseHostRoleIsReleasedIsHostedByNobody(): void
    {
        $host = Uuid::v4();
        $session = SyncedPartySession::create($host, PartyKind::Jam);

        $session->releaseHost();

        self::assertNull($session->getHostUserId());
        self::assertSame(MemberRole::Member, $session->roleOf($host));
    }

    /** A fixed instant, the given seconds after an arbitrary origin. */
    private static function at(float $seconds): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-12 12:00:00.000000 UTC')->modify(sprintf('+%d microseconds', (int) round($seconds * 1_000_000)));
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

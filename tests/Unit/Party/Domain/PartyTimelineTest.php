<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Domain;

use App\Party\Domain\Exception\PartyControlDeniedException;
use App\Party\Domain\Exception\PartyEndedException;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The timeline is driven here with fixed instants, counted in seconds from 18:00:00 UTC. The
 * host Anna joins at 0 s, Cleo at 1 s and Ben at 2 s, so their leases run out at 60, 61 and
 * 62 s unless they report; each report renews the reporter's lease for 60 s. Cleo may not
 * host. The queue holds two items of 100 s each, the first cued, unless a test says otherwise.
 */
final class PartyTimelineTest extends TestCase
{
    private const string ORIGIN = '2026-12-12 18:00:00.000000';

    private SyncedPartySession $session;
    /** @var array<string, PartyParticipant> by name */
    private array $people = [];
    /** @var array<string, Uuid> by name */
    private array $users = [];
    /** @var list<PartyItem> */
    private array $items = [];
    /** @var array<string, ?float> by item ID */
    private array $durations = [];
    /** @var array<string, bool> by user ID */
    private array $mayHost = [];
    private PartyTimeline $timeline;

    protected function setUp(): void
    {
        $this->party(PartyKind::WatchParty);
    }

    public function testAStartWaitsForEveryFollowingMemberToLoadTheItemAndPlaysOnceTheyHave(): void
    {
        $this->loaded('anna', 1.0);
        $this->steer('anna', PartyAction::Start, 5.0);

        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());
        $this->assertStateDeadline(DeadlineKind::ItemStart, 15.0);

        $this->loaded('cleo', 6.0);
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState(), 'Ben has not loaded yet.');

        $this->loaded('ben', 7.0);

        $this->assertPlayingFrom(0.0, 7.0);
        self::assertNull($this->session->getStateDeadlineKind());
    }

    public function testTheItemStartsAfterTenSecondsWhileAMemberIsStillLoading(): void
    {
        $this->loaded('anna', 1.0);
        $this->loaded('cleo', 1.0);
        $this->steer('anna', PartyAction::Start, 5.0);

        $this->timeline->settle($this->at(14.9));
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());

        $this->timeline->settle($this->at(20.0));

        $this->assertPlayingFrom(0.0, 15.0);
        self::assertEqualsWithDelta(5.0, $this->session->positionAt($this->at(20.0)), 1e-6);
    }

    public function testAStartWhenEveryFollowingMemberHasLoadedPlaysAtOnce(): void
    {
        $this->everyoneLoaded(1.0);

        $this->steer('anna', PartyAction::Start, 5.0);

        $this->assertPlayingFrom(0.0, 5.0);
    }

    public function testAMemberWhoIsAwayIsNotWaitedForAtTheItemStart(): void
    {
        $this->loaded('anna', 30.0);
        $this->loaded('cleo', 30.0);
        $this->timeline->settle($this->at(63.0));
        self::assertSame(MemberState::Away, $this->people['ben']->getMemberState());

        $this->steer('anna', PartyAction::Start, 64.0);

        $this->assertPlayingFrom(0.0, 64.0);
    }

    /** @return iterable<string, array{PartyKind, float}> */
    public static function countdowns(): iterable
    {
        yield 'a watch party counts down from 10 s' => [PartyKind::WatchParty, 10.0];
        yield 'a jam counts down from 3 s' => [PartyKind::Jam, 3.0];
    }

    #[DataProvider('countdowns')]
    public function testWhenAnItemEndsTheCountdownToTheNextStartsAtTheKindsStartingValue(PartyKind $kind, float $countdown): void
    {
        $this->party($kind);
        $this->playingFrom(10.0);

        $this->keepPresentUntil(105.0);
        $this->timeline->settle($this->at(111.0));

        self::assertSame(ItemState::Played, $this->items[0]->getItemState());
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());
        self::assertTrue($this->session->getCurrentItemId()?->equals($this->items[0]->getId()), 'The party stays on the finished item during the countdown.');
        self::assertEqualsWithDelta(100.0, $this->session->getAnchorPosition(), 1e-6);
        $this->assertStateDeadline(DeadlineKind::Countdown, 110.0 + $countdown);

        $this->timeline->settle($this->at(110.0 + $countdown));

        self::assertTrue($this->session->getCurrentItemId()?->equals($this->items[1]->getId()));
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());
        self::assertEqualsWithDelta(0.0, $this->session->getAnchorPosition(), 1e-6);
        $this->assertStateDeadline(DeadlineKind::ItemStart, 120.0 + $countdown);
    }

    public function testCancellingTheCountdownLeavesThePartyIdleOnTheFinishedItemUntilAStartStartsTheNext(): void
    {
        $this->playingFrom(10.0);
        $this->keepPresentUntil(105.0);
        $this->timeline->settle($this->at(112.0));
        $this->assertStateDeadline(DeadlineKind::Countdown, 120.0);

        $this->steer('anna', PartyAction::CancelCountdown, 113.0);

        self::assertNull($this->session->getStateDeadlineKind());
        $this->timeline->settle($this->at(150.0));
        $this->keepPresent(150.0);
        self::assertTrue($this->session->getCurrentItemId()?->equals($this->items[0]->getId()), 'Nothing starts the next item while the party is idle.');
        self::assertSame(ItemState::Queued, $this->items[1]->getItemState());

        $this->steer('anna', PartyAction::Start, 151.0);

        self::assertTrue($this->session->getCurrentItemId()?->equals($this->items[1]->getId()));
        $this->assertStateDeadline(DeadlineKind::ItemStart, 161.0);
    }

    public function testAMemberWithoutControlWhoCancelsTheCountdownIsRefused(): void
    {
        $this->playingFrom(10.0);
        $this->keepPresentUntil(105.0);
        $this->timeline->settle($this->at(112.0));

        $this->expectException(PartyControlDeniedException::class);

        $this->steer('ben', PartyAction::CancelCountdown, 113.0);
    }

    public function testWhenTheLastItemEndsThePartyStaysIdleOnIt(): void
    {
        $this->party(PartyKind::WatchParty, items: 1);
        $this->playingFrom(10.0);
        $this->keepPresentUntil(105.0);

        $this->timeline->settle($this->at(115.0));

        self::assertSame(ItemState::Played, $this->items[0]->getItemState());
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());
        self::assertNull($this->session->getStateDeadlineKind());
        self::assertTrue($this->session->isActive());
    }

    public function testAPauseFromAMemberWithoutControlStepsThemOutAndThePartyPlaysOn(): void
    {
        $this->playingFrom(10.0);

        $this->steer('ben', PartyAction::Pause, 20.0);

        self::assertSame(MemberState::SteppedOut, $this->people['ben']->getMemberState());
        $this->assertPlayingFrom(0.0, 10.0);
    }

    public function testWithSharedControlAMembersPausePausesTheParty(): void
    {
        $this->playingFrom(10.0);
        $this->steer('anna', PartyAction::SetSharedControl, 15.0, enabled: true);

        $this->steer('ben', PartyAction::Pause, 20.0);

        self::assertSame(MemberState::Following, $this->people['ben']->getMemberState());
        self::assertSame(PlaybackState::Paused, $this->session->getPlaybackState());
        self::assertEqualsWithDelta(10.0, $this->session->getAnchorPosition(), 1e-6);
    }

    public function testOnlyTheHostSharesControl(): void
    {
        $this->expectException(PartyControlDeniedException::class);

        $this->steer('ben', PartyAction::SetSharedControl, 15.0, enabled: true);
    }

    public function testASeekFromAMemberWithoutControlStepsThemOutAndTheyComeBackWithBackToTheParty(): void
    {
        $this->playingFrom(10.0);

        $this->steer('ben', PartyAction::Seek, 20.0, position: 3.0);

        self::assertSame(MemberState::SteppedOut, $this->people['ben']->getMemberState());
        $this->assertPlayingFrom(0.0, 10.0);

        $this->steer('ben', PartyAction::Return, 25.0);

        self::assertSame(MemberState::Following, $this->people['ben']->getMemberState());
    }

    public function testTwoSeeksUnderSharedControlInTheSameSecondApplyInTurnAndTheSecondWins(): void
    {
        $this->playingFrom(10.0);
        $this->steer('anna', PartyAction::SetSharedControl, 15.0, enabled: true);

        $this->steer('ben', PartyAction::Seek, 20.1, position: 40.0);
        $this->steer('cleo', PartyAction::Seek, 20.6, position: 70.0);

        $this->assertPlayingFrom(70.0, 20.6);
    }

    public function testAStepOutTakesTheMemberOutOfThePartyUntilTheItemChanges(): void
    {
        $this->party(PartyKind::Jam);
        $this->playingFrom(10.0);
        $this->steer('cleo', PartyAction::StepOut, 20.0);
        $this->keepPresentUntil(105.0);
        self::assertSame(MemberState::SteppedOut, $this->people['cleo']->getMemberState());

        $this->timeline->settle($this->at(113.0));

        self::assertTrue($this->session->getCurrentItemId()?->equals($this->items[1]->getId()));
        self::assertSame(MemberState::Following, $this->people['cleo']->getMemberState());
    }

    public function testWithWaitForEveryoneABufferingMemberHoldsThePartyAndAfter30SecondsItResumesAndTheyCatchUp(): void
    {
        $this->steer('anna', PartyAction::SetWaitForEveryone, 1.0, enabled: true);
        $this->playingFrom(10.0);

        $this->report('ben', 20.0, SyncHealth::Buffering);

        self::assertSame(PlaybackState::Paused, $this->session->getPlaybackState());
        self::assertEqualsWithDelta(10.0, $this->session->getAnchorPosition(), 1e-6);
        $this->assertStateDeadline(DeadlineKind::Hold, 50.0);

        $this->report('anna', 45.0);
        $this->report('cleo', 45.0);
        $this->report('ben', 45.0, SyncHealth::Buffering);
        $this->timeline->settle($this->at(51.0));

        $this->assertPlayingFrom(10.0, 50.0);
        self::assertSame(SyncHealth::CatchingUp, $this->people['ben']->getSyncHealth());

        $this->report('ben', 60.0, SyncHealth::Buffering);

        self::assertSame(PlaybackState::Playing, $this->session->getPlaybackState(), 'Ben spent his hold on this item.');
    }

    public function testAHoldEndsAsSoonAsTheBufferingMemberIsReady(): void
    {
        $this->steer('anna', PartyAction::SetWaitForEveryone, 1.0, enabled: true);
        $this->playingFrom(10.0);
        $this->report('ben', 20.0, SyncHealth::Buffering);

        $this->report('ben', 24.0, SyncHealth::InSync);

        $this->assertPlayingFrom(10.0, 24.0);
        self::assertNull($this->session->getStateDeadlineKind());

        $this->report('ben', 30.0, SyncHealth::Buffering);

        $this->assertStateDeadline(DeadlineKind::Hold, 60.0);
    }

    public function testASteppedOutMembersBufferingHoldsNobody(): void
    {
        $this->steer('anna', PartyAction::SetWaitForEveryone, 1.0, enabled: true);
        $this->playingFrom(10.0);
        $this->steer('cleo', PartyAction::StepOut, 15.0);

        $this->report('cleo', 20.0, SyncHealth::Buffering);

        $this->assertPlayingFrom(0.0, 10.0);
        self::assertSame(SyncHealth::Buffering, $this->people['cleo']->getSyncHealth());
    }

    public function testWithWaitForEveryoneAMemberWithoutAStreamStartsNoHoldAndEndsTheOneTheirBufferingStarted(): void
    {
        $this->steer('anna', PartyAction::SetWaitForEveryone, 1.0, enabled: true);
        $this->playingFrom(10.0);

        $this->report('cleo', 20.0, SyncHealth::NoStream);

        $this->assertPlayingFrom(0.0, 10.0);
        self::assertNull($this->session->getStateDeadlineKind());
        self::assertSame(SyncHealth::NoStream, $this->people['cleo']->getSyncHealth());

        $this->report('ben', 30.0, SyncHealth::Buffering);
        $this->assertStateDeadline(DeadlineKind::Hold, 60.0);

        $this->report('ben', 34.0, SyncHealth::NoStream);

        $this->assertPlayingFrom(20.0, 34.0);
        self::assertNull($this->session->getStateDeadlineKind(), 'Nobody buffers any more, so the hold ends.');
    }

    public function testWithoutWaitForEveryoneABufferingMemberHoldsNobody(): void
    {
        $this->playingFrom(10.0);

        $this->report('ben', 20.0, SyncHealth::Buffering);

        $this->assertPlayingFrom(0.0, 10.0);
    }

    public function testAMemberWhoseLeaseRunsOutIsAwayAndAReportBringsThemBack(): void
    {
        $this->report('anna', 50.0);
        $this->report('cleo', 50.0);

        $this->timeline->settle($this->at(61.9));
        self::assertSame(MemberState::Following, $this->people['ben']->getMemberState());

        $this->timeline->settle($this->at(62.0));
        self::assertSame(MemberState::Away, $this->people['ben']->getMemberState());

        $this->report('ben', 70.0);

        self::assertSame(MemberState::Following, $this->people['ben']->getMemberState());
        self::assertEquals($this->at(130.0), $this->people['ben']->getLeaseExpiresAt());
    }

    public function testAReportFromAnotherDeviceThanTheFollowingOneRenewsNothing(): void
    {
        $this->timeline->follow($this->users['ben'], 'ben-laptop', $this->at(10.0));

        $this->timeline->report($this->users['ben'], 'ben-phone', $this->at(50.0), $this->items[0]->getPublicId(), SyncHealth::Buffering, 1.0, 0.0, loaded: true, ended: false);

        self::assertEquals($this->at(70.0), $this->people['ben']->getLeaseExpiresAt());
        self::assertNull($this->people['ben']->getSyncHealth());
        self::assertFalse($this->people['ben']->hasLoadedItem());
    }

    public function testAnAwayHostsRolePassesToTheEarliestJoinedMemberWhoMayHost(): void
    {
        $this->playingFrom(10.0);
        $this->report('cleo', 55.0);
        $this->report('ben', 55.0);

        $this->timeline->settle($this->at(70.5));

        self::assertSame(MemberState::Away, $this->people['anna']->getMemberState());
        self::assertTrue($this->session->isHostedBy($this->users['ben']), 'Cleo joined before Ben but may not host.');
    }

    public function testAnAwayHostKeepsTheRoleWhileNoPresentMemberMayHost(): void
    {
        $this->playingFrom(10.0);
        $this->report('cleo', 55.0);

        $this->timeline->settle($this->at(71.0));

        self::assertSame(MemberState::Away, $this->people['anna']->getMemberState());
        self::assertTrue($this->session->isHostedBy($this->users['anna']));
        self::assertTrue($this->session->isActive());
    }

    public function testWhenTheHostLeavesWhilePlayingAndNobodyLeftMayHostThePartyPlaysToTheItemsEndAndEnds(): void
    {
        $this->playingFrom(10.0);
        $this->timeline->leave($this->users['ben'], LeaveReason::Left, $this->at(20.0));

        $this->timeline->leave($this->users['anna'], LeaveReason::Left, $this->at(30.0));
        $this->timeline->settle($this->at(30.0));

        self::assertNull($this->session->getHostUserId());
        self::assertTrue($this->session->isActive());
        $this->assertStateDeadline(DeadlineKind::TailEnd, 110.0);

        $this->keepPresentUntil(100.0);
        $this->timeline->settle($this->at(120.0));

        self::assertFalse($this->session->isActive());
        self::assertEquals($this->at(110.0), $this->session->getEndedAt());
        self::assertSame(ItemState::Played, $this->items[0]->getItemState());
        self::assertSame(LeaveReason::PartyEnded, $this->people['cleo']->getLeaveReason());
    }

    public function testWhenTheHostLeavesWhilePausedAndNobodyLeftMayHostThePartyEndsAtOnce(): void
    {
        $this->playingFrom(10.0);
        $this->steer('anna', PartyAction::Pause, 20.0);
        $this->timeline->leave($this->users['ben'], LeaveReason::Left, $this->at(25.0));

        $this->timeline->leave($this->users['anna'], LeaveReason::Left, $this->at(30.0));
        $this->timeline->settle($this->at(30.0));

        self::assertFalse($this->session->isActive());
        self::assertEquals($this->at(30.0), $this->session->getEndedAt());
        self::assertSame(LeaveReason::PartyEnded, $this->people['cleo']->getLeaveReason());
    }

    public function testWhenTheHostLeavesTheEarliestJoinedMemberWhoMayHostTakesOver(): void
    {
        $this->timeline->leave($this->users['anna'], LeaveReason::Left, $this->at(30.0));
        $this->timeline->settle($this->at(30.0));

        self::assertTrue($this->session->isHostedBy($this->users['ben']));
    }

    public function testThePartyEndsWhenItsLastMemberLeaves(): void
    {
        foreach (['ben', 'cleo', 'anna'] as $name) {
            $this->timeline->leave($this->users[$name], LeaveReason::Left, $this->at(30.0));
        }
        $this->timeline->settle($this->at(30.0));

        self::assertFalse($this->session->isActive());
    }

    public function testAPartyWithNoLiveLeaseForTenMinutesEndsWithNoRequestBetween(): void
    {
        $this->playingFrom(10.0);

        $this->timeline->settle($this->at(669.9));
        self::assertTrue($this->session->isActive(), 'The last lease, renewed by the reports at 10 s, ran out at 70 s.');

        $this->timeline->settle($this->at(700.0));

        self::assertFalse($this->session->isActive());
        self::assertEquals($this->at(670.0), $this->session->getEndedAt());
        foreach ($this->people as $participant) {
            self::assertSame(LeaveReason::PartyEnded, $participant->getLeaveReason());
        }
    }

    public function testAnItemWithoutADurationEndsWhenAFollowingMemberReportsThatItsMediaEnded(): void
    {
        $this->party(PartyKind::Jam, duration: null);
        $this->playingFrom(10.0);
        $this->timeline->settle($this->at(40.0));
        self::assertSame(PlaybackState::Playing, $this->session->getPlaybackState(), 'Without a duration only a report ends the item.');

        $this->steer('cleo', PartyAction::StepOut, 41.0);
        $this->report('cleo', 49.0, ended: true);
        self::assertSame(PlaybackState::Playing, $this->session->getPlaybackState(), 'A stepped-out member plays on their own.');

        $this->report('ben', 50.0, ended: true);

        self::assertSame(ItemState::Played, $this->items[0]->getItemState());
        self::assertEqualsWithDelta(40.0, $this->session->getAnchorPosition(), 1e-6);
        $this->assertStateDeadline(DeadlineKind::Countdown, 53.0);
    }

    public function testAReportAboutAnItemThatIsNoLongerCurrentLoadsNothing(): void
    {
        $this->timeline->report($this->users['ben'], 'ben-laptop', $this->at(5.0), $this->items[1]->getPublicId(), SyncHealth::InSync, 0.0, null, loaded: true, ended: false);

        self::assertFalse($this->people['ben']->hasLoadedItem());
    }

    public function testASkipLeavesTheCurrentItemAndStartsTheNext(): void
    {
        $this->playingFrom(10.0);

        $this->steer('anna', PartyAction::Skip, 30.0);

        self::assertSame(ItemState::Skipped, $this->items[0]->getItemState());
        self::assertTrue($this->session->getCurrentItemId()?->equals($this->items[1]->getId()));
        $this->assertStateDeadline(DeadlineKind::ItemStart, 40.0);
    }

    public function testCommandsToAnEndedPartyAreRefused(): void
    {
        $this->timeline->end($this->users['anna'], $this->at(10.0));

        $this->expectException(PartyEndedException::class);

        $this->steer('anna', PartyAction::Play, 11.0);
    }

    public function testTheDeadlineIsTheStateDeadlineWhenItComesFirst(): void
    {
        $this->loaded('anna', 1.0);
        $this->steer('anna', PartyAction::Start, 5.0);

        self::assertEquals($this->at(15.0), $this->timeline->deadline());
    }

    public function testTheDeadlineIsThePlayingItemsEndWhenItComesFirst(): void
    {
        $this->playingFrom(10.0);
        $this->keepPresentUntil(100.0);

        self::assertEquals($this->at(110.0), $this->timeline->deadline());
    }

    public function testTheDeadlineIsTheEarliestLiveLeaseExpiryWhenItComesFirst(): void
    {
        $this->playingFrom(10.0);
        $this->report('ben', 20.0);

        self::assertEquals($this->at(70.0), $this->timeline->deadline());
    }

    public function testTheDeadlineIsTheAbandonInstantOnceEveryLeaseHasRunOut(): void
    {
        $this->timeline->settle($this->at(100.0));

        self::assertEquals($this->at(662.0), $this->timeline->deadline());
    }

    public function testAnEndedPartyHasNoDeadline(): void
    {
        $this->timeline->end($this->users['anna'], $this->at(10.0));

        self::assertNull($this->timeline->deadline());
    }

    private function party(PartyKind $kind, int $items = 2, ?float $duration = 100.0): void
    {
        $this->users = ['anna' => Uuid::v4(), 'cleo' => Uuid::v4(), 'ben' => Uuid::v4()];
        $this->mayHost = [
            $this->users['anna']->toString() => true,
            $this->users['cleo']->toString() => false,
            $this->users['ben']->toString() => true,
        ];
        $this->session = SyncedPartySession::create($this->users['anna'], $kind);
        $this->items = [];
        $this->durations = [];
        for ($position = 0; $position < $items; ++$position) {
            $item = PartyItem::queue($this->session, $kind->media(), Uuid::v4(), $this->users['anna'], $position);
            $this->items[] = $item;
            $this->durations[$item->getId()->toString()] = $duration;
        }
        $this->session->cue($this->items[0], $this->at(0.0));
        $this->people = [];
        foreach (array_keys($this->users) as $joined => $name) {
            $this->people[$name] = PartyParticipant::join($this->users[$name], $this->session->getId(), $this->at((float) $joined));
        }

        $this->timeline = new PartyTimeline(
            $this->session,
            array_values($this->people),
            $this->items,
            fn (PartyItem $item): ?float => $this->durations[$item->getId()->toString()],
            fn (Uuid $user): bool => $this->mayHost[$user->toString()],
        );
    }

    private function at(float $seconds): DateTimeImmutable
    {
        $origin = new DateTimeImmutable(self::ORIGIN, new DateTimeZone('UTC'));

        return DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', (float) $origin->format('U') + $seconds))
            ->setTimezone(new DateTimeZone('UTC'));
    }

    private function steer(string $name, PartyAction $action, float $at, ?float $position = null, ?bool $enabled = null): void
    {
        $this->timeline->settle($this->at($at));
        $this->timeline->steer($this->users[$name], $action, $this->at($at), $position, $enabled);
        $this->timeline->settle($this->at($at));
    }

    private function report(string $name, float $at, SyncHealth $health = SyncHealth::InSync, bool $loaded = false, bool $ended = false): void
    {
        $this->timeline->settle($this->at($at));
        $this->timeline->report(
            $this->users[$name],
            $name . '-laptop',
            $this->at($at),
            $this->session->getCurrentItemId() === null ? null : $this->currentItem()->getPublicId(),
            $health,
            $this->session->positionAt($this->at($at)),
            0.0,
            $loaded,
            $ended,
        );
        $this->timeline->settle($this->at($at));
    }

    private function loaded(string $name, float $at): void
    {
        $this->report($name, $at, loaded: true);
    }

    private function everyoneLoaded(float $at): void
    {
        foreach (array_keys($this->people) as $name) {
            $this->loaded($name, $at);
        }
    }

    /** Every member reports in sync at the instant, so no lease runs out before the scenario's next step. */
    private function keepPresent(float $at): void
    {
        foreach (array_keys($this->people) as $name) {
            if ($this->people[$name]->isLive()) {
                $this->report($name, $at);
            }
        }
    }

    /** Every live member reports every 50 s from 50 s on, up to the instant. */
    private function keepPresentUntil(float $until): void
    {
        for ($at = 50.0; $at <= $until; $at += 50.0) {
            $this->keepPresent($at);
        }
        $this->keepPresent($until);
    }

    /** Everyone has loaded the first item and the host starts it at the instant. */
    private function playingFrom(float $at): void
    {
        $this->everyoneLoaded($at);
        $this->steer('anna', PartyAction::Start, $at);
        $this->assertPlayingFrom(0.0, $at);
    }

    private function currentItem(): PartyItem
    {
        foreach ($this->items as $item) {
            if ($this->session->getCurrentItemId()?->equals($item->getId()) === true) {
                return $item;
            }
        }

        self::fail('The party has no current item.');
    }

    private function assertPlayingFrom(float $position, float $at): void
    {
        self::assertSame(PlaybackState::Playing, $this->session->getPlaybackState());
        self::assertEqualsWithDelta($position, $this->session->getAnchorPosition(), 1e-6);
        self::assertEquals($this->at($at), $this->session->getAnchorAt());
    }

    private function assertStateDeadline(DeadlineKind $kind, float $at): void
    {
        self::assertSame($kind, $this->session->getStateDeadlineKind());
        self::assertEquals($this->at($at), $this->session->getStateDeadlineAt());
    }
}

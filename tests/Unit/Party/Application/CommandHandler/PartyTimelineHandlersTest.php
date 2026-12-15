<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\ReportPartyPlaybackCommand;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\CommandHandler\ReportPartyPlaybackHandler;
use App\Party\Application\CommandHandler\SettlePartyHandler;
use App\Party\Application\CommandHandler\SteerPartyHandler;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\PartyItemCompleted;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The commands, reports and reads of a party timeline, each one turn under the party's lock, and
 * the observation a link preview reads without one.
 * The party and its participations are kept in memory, and a read hands out a copy, so only what
 * a turn saves is stored. Anna hosts a watch party that plays a 100 s video from its start at
 * the first instant; Ben joined a second later. Both players reported at that instant.
 */
final class PartyTimelineHandlersTest extends TestCase
{
    private ?SyncedPartySession $session = null;
    private InMemoryPartyParticipants $participants;
    private PartyTurns $turns;
    private Uuid $anna;
    private Uuid $ben;
    private bool $inTransaction = false;
    private int $sessionSaves = 0;
    private int $sessionLocks = 0;
    private int $transactions = 0;
    private Uuid $itemId;
    /** @var list<object> */
    private array $dispatched = [];
    private SteerPartyHandler $steer;
    private ReportPartyPlaybackHandler $report;
    private SettlePartyHandler $settle;
    private PartyTimelines $timelines;
    /** @var ?\Closure(): void runs before each read of the party or its members that the code under test makes */
    private ?\Closure $readHook = null;

    protected function setUp(): void
    {
        $this->turns = new PartyTurns(new DateTimeImmutable('2026-12-12T12:00:00+00:00'));
        [$this->anna, $this->ben] = [Uuid::v4(), Uuid::v4()];
        $start = $this->turns->now;

        $session = SyncedPartySession::create($this->anna, PartyKind::WatchParty);
        $video = Uuid::v4();
        $item = PartyItem::queue($session, MediaKind::Video, $video, $this->anna, 0);
        $this->itemId = $item->getId();
        $session->cue($item, $start);
        $session->play($start, 0.0);
        $this->session = $session;
        $this->turns->putItem($item);
        $this->turns->durations[$video->toString()] = 100.0;

        $this->participants = new InMemoryPartyParticipants($this->beforeRead(...));
        $this->participants->put(PartyParticipant::join($this->anna, $session->getId(), $start));
        $this->participants->put(PartyParticipant::join($this->ben, $session->getId(), $start->modify('+1 second')));

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $read = fn (Uuid $id): ?SyncedPartySession => $this->session?->getId()->equals($id) === true
            ? SyncedPartySession::reconstitute(clone $this->session->getState())
            : null;
        $sessions->method('findFreshByUuid')->willReturnCallback(function (Uuid $id) use ($read): ?SyncedPartySession {
            $this->beforeRead();

            return $read($id);
        });
        $sessions->method('lockByUuid')->willReturnCallback(function (Uuid $id) use ($read): ?SyncedPartySession {
            ++$this->sessionLocks;

            return $read($id);
        });
        $sessions->method('save')->willReturnCallback(function (SyncedPartySession $saved): void {
            ++$this->sessionSaves;
            $this->session = SyncedPartySession::reconstitute(clone $saved->getState());
        });

        // Commits what the operation stored, or, when it throws, puts back what was stored before.
        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $session = $this->session === null ? null : clone $this->session->getState();
            $participations = $this->participants->inSession($this->sessionId());
            $receipts = $this->turns->receipts;
            ++$this->transactions;
            $this->inTransaction = true;
            try {
                return $operation();
            } catch (\Throwable $error) {
                $this->session = $session === null ? null : SyncedPartySession::reconstitute($session);
                foreach ($participations as $participation) {
                    $this->participants->put($participation);
                }
                $this->turns->receipts = $receipts;
                throw $error;
            } finally {
                $this->inTransaction = false;
            }
        });

        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertSame(
                $event instanceof PartyItemCompleted,
                $this->inTransaction,
                'The outbox captures an item\'s completion in the turn\'s transaction; the other events leave after the commit.',
            );
            $this->dispatched[] = $event;

            return $event;
        });

        $this->timelines = $this->turns->timelines($sessions, new PartyMemberService($this->participants), $transaction, $events, new PartySettings()->hosting());
        $this->steer = new SteerPartyHandler($this->timelines);
        $this->report = new ReportPartyPlaybackHandler($this->timelines);
        $this->settle = new SettlePartyHandler($this->timelines);
    }

    public function testAnAcceptedCommandAdvancesTheRevisionOnceAndAnswersWithIt(): void
    {
        $this->turns->advance(20.0);

        $result = ($this->steer)($this->command($this->anna, PartyAction::Pause));

        self::assertSame(1, $result->commandRevision);
        self::assertFalse($result->replayed);
        self::assertSame(1, $this->session?->getRevision());
        self::assertSame(PlaybackState::Paused, $this->session->getPlaybackState());
        self::assertSame(20.0, $this->session->getAnchorPosition());
        self::assertSame([PartyTimelineChanged::class], array_map(get_class(...), $this->dispatched));
        $changed = $this->dispatched[0];
        self::assertInstanceOf(PartyTimelineChanged::class, $changed);
        self::assertSame(1, $changed->getRevision());
    }

    public function testACommandSentAgainWithItsRequestIdAnswersWithTheRevisionItProducedAndChangesNothing(): void
    {
        $pause = $this->command($this->anna, PartyAction::Pause);
        $this->turns->advance(20.0);
        $first = ($this->steer)($pause);
        $this->turns->advance(5.0);
        ($this->steer)($this->command($this->anna, PartyAction::Play));
        $before = clone $this->session?->getState();
        $this->dispatched = [];
        $this->turns->advance(1.0);

        $again = ($this->steer)($pause);

        self::assertTrue($again->replayed);
        self::assertSame($first->commandRevision, $again->commandRevision);
        self::assertEquals($before, $this->session?->getState(), 'The party plays on as the later command left it.');
        self::assertSame(PlaybackState::Playing, $this->session->getPlaybackState());
        self::assertSame([], $this->dispatched);
    }

    public function testARefusedCommandChangesNothingAndRecordsNoRequestId(): void
    {
        $before = clone $this->session?->getState();
        $skip = $this->command($this->ben, PartyAction::Skip);

        try {
            ($this->steer)($skip);
            self::fail('A skip from a member without control was not refused.');
        } catch (AccessDeniedException) {
        }

        self::assertEquals($before, $this->session?->getState());
        self::assertSame([], $this->turns->receipts);
        self::assertSame([], $this->dispatched);
    }

    public function testAPauseFromAMemberWithoutControlStepsThemOutAndThePartyPlaysOn(): void
    {
        $this->turns->advance(20.0);

        $result = ($this->steer)($this->command($this->ben, PartyAction::Pause));

        self::assertSame(PlaybackState::Playing, $this->session?->getPlaybackState());
        self::assertSame(MemberState::SteppedOut, $this->participants->stored($this->ben, $this->sessionId())?->getMemberState());
        self::assertSame(1, $result->commandRevision, 'Stepping out is a change the members see.');
    }

    public function testACommandToAnEndedPartyIsRefusedAsEnded(): void
    {
        $this->session?->endSession($this->turns->now);

        try {
            ($this->steer)($this->command($this->anna, PartyAction::Pause));
            self::fail('A command to an ended party was not refused.');
        } catch (PartyRefusedException $refused) {
            self::assertSame(PartyRefusal::Ended, $refused->refusal);
        }
    }

    public function testACommandFromAUserWhoTakesNoPartIsAnsweredAsForAPartyThatDoesNotExist(): void
    {
        $this->expectException(PartyNotFoundException::class);

        ($this->steer)($this->command(Uuid::v4(), PartyAction::Pause));
    }

    public function testAReportRenewsTheLeaseAndOnlyAChangeOfWhatMembersSeeAdvancesTheRevision(): void
    {
        $this->turns->advance(10.0);
        $first = ($this->report)($this->report($this->ben));
        $this->turns->advance(2.0);

        $second = ($this->report)($this->report($this->ben));

        self::assertSame(1, $first->session->getRevision(), 'The first report shows the member in sync.');
        self::assertSame(1, $second->session->getRevision(), 'The same health again changes nothing members see.');
        self::assertNull($second->commandRevision);
        $ben = $this->participants->stored($this->ben, $this->sessionId());
        self::assertEquals($this->turns->now->modify('+60 seconds'), $ben?->getLeaseExpiresAt());
        self::assertSame(SyncHealth::InSync, $ben->getSyncHealth());
        self::assertSame(12.0, $ben->getReportedPosition());
    }

    public function testReadingAPartySettlesWhatFellDue(): void
    {
        // The 100 s item ended while nobody sent anything; its last item leaves the party idle.
        $this->turns->advance(100.0);
        foreach ([$this->anna, $this->ben] as $member) {
            $participation = $this->participants->stored($member, $this->sessionId());
            $participation?->renewLease($this->turns->now);
            $this->participants->put($participation ?? self::fail('No participation.'));
        }

        $result = ($this->settle)(new SettlePartyCommand($this->sessionId()));

        self::assertSame(PlaybackState::Stopped, $result->session->getPlaybackState());
        self::assertSame(100.0, $result->session->getAnchorPosition());
        self::assertSame(PlaybackState::Stopped, $this->session?->getPlaybackState(), 'The settled party is stored.');
    }

    public function testAnItemThatPlayedToItsEndIsRecordedInTheTurnWithTheMembersFollowingIt(): void
    {
        $this->turns->advance(50.0);
        foreach ([$this->anna, $this->ben] as $member) {
            $participation = $this->participants->stored($member, $this->sessionId());
            $participation?->renewLease($this->turns->now);
            $this->participants->put($participation ?? self::fail('No participation.'));
        }
        $this->turns->advance(55.0);

        ($this->settle)(new SettlePartyCommand($this->sessionId()));

        self::assertSame([PartyItemCompleted::class, PartyTimelineChanged::class], array_map(get_class(...), $this->dispatched));
        $completed = $this->dispatched[0];
        self::assertInstanceOf(PartyItemCompleted::class, $completed);
        $followers = array_map(static fn (Uuid $id): string => $id->toString(), $completed->getFollowerIds());
        self::assertEqualsCanonicalizing([$this->anna->toString(), $this->ben->toString()], $followers);
        self::assertEquals($this->turns->now->modify('-5 seconds'), $completed->occurredAt(), 'The 100 s item ended 5 s before the turn.');
    }

    public function testReadingAPartyThatHasNothingDueWritesNothing(): void
    {
        foreach ([$this->anna, $this->ben] as $member) {
            $participation = $this->participants->stored($member, $this->sessionId());
            $participation?->renewLease($this->turns->now);
            $this->participants->put($participation ?? self::fail('No participation.'));
        }
        ($this->settle)(new SettlePartyCommand($this->sessionId()));
        $stored = clone ($this->session ?? self::fail('No party.'))->getState();
        $this->sessionSaves = 0;

        $this->turns->advance(1.0);
        ($this->settle)(new SettlePartyCommand($this->sessionId()));

        self::assertSame(0, $this->sessionSaves, 'A read that settles nothing does not save the party.');
        self::assertEquals($stored, $this->session->getState());
    }

    public function testAPartyNobodyFollowedForTenMinutesEndsWhenItIsSettled(): void
    {
        // Ben's lease, the later one, ran out 60 s after he joined; ten minutes on, the party is abandoned.
        $this->turns->advance(1.0 + 60.0 + 600.0);

        $result = ($this->settle)(new SettlePartyCommand($this->sessionId()));

        self::assertFalse($result->session->isActive());
        self::assertFalse($this->session?->isActive());
        self::assertSame(LeaveReason::PartyEnded, $this->participants->stored($this->anna, $this->sessionId())?->getLeaveReason());
        self::assertContains(PartySessionEnded::class, array_map(get_class(...), $this->dispatched));
    }

    public function testObservingAPartySettlesItInMemoryWithoutALockAndStoresAndSendsNothing(): void
    {
        // The 100 s item played to its end, and ten minutes after Ben's lease ran out the party was abandoned.
        $this->turns->advance(1.0 + 60.0 + 600.0);
        $stored = clone ($this->session ?? self::fail('No party.'))->getState();
        $item = $this->turns->storedItem($this->itemId)?->getState();

        $observed = $this->timelines->observe($this->sessionId());

        self::assertFalse($observed->session->isActive(), 'The observation shows the end that fell due.');
        self::assertEquals($this->turns->now, $observed->observedAt);
        self::assertSame($stored->revision, $observed->session->getRevision(), 'Nothing advances the revision.');
        self::assertSame([LeaveReason::PartyEnded, LeaveReason::PartyEnded], array_map(static fn (PartyParticipant $member): ?LeaveReason => $member->getLeaveReason(), $observed->members));
        self::assertSame([0, 0, 0], [$this->sessionLocks, $this->transactions, $this->sessionSaves]);
        self::assertEquals($stored, $this->session->getState());
        self::assertEquals($item, $this->turns->storedItem($this->itemId)?->getState());
        self::assertNull($this->participants->stored($this->anna, $this->sessionId())?->getLeaveReason());
        self::assertSame([], $this->dispatched, 'Not even the item\'s completion goes to the outbox.');
    }

    public function testAnAdministratorsEndThatCommitsBetweenTheObservationsReadsShowsAsTheAdministratorsEnd(): void
    {
        // The end commits right after the observation's first read of the party or its members.
        $reads = 0;
        $this->readHook = function () use (&$reads): void {
            if (++$reads < 2) {
                return;
            }
            $this->readHook = null;
            $this->timelines->take($this->sessionId(), static function (PartyTimeline $timeline, DateTimeImmutable $now): void {
                $timeline->endByAdministrator($now);
            });
        };

        $observed = $this->timelines->observe($this->sessionId());

        self::assertNull($this->readHook, 'The end committed during the observation.');
        self::assertFalse($observed->session->isActive());
        self::assertTrue($observed->session->wasEndedByAdministrator(), 'The link preview says an administrator ended the party.');
    }

    public function testObservingAPartyThatDoesNotExistAnswersAsForAPartyThatDoesNotExist(): void
    {
        $this->expectException(PartyNotFoundException::class);

        $this->timelines->observe(Uuid::v4());
    }

    private function command(Uuid $userId, PartyAction $action): SteerPartyCommand
    {
        return new SteerPartyCommand($this->sessionId(), $userId, Uuid::v4(), $action);
    }

    private function report(Uuid $userId): ReportPartyPlaybackCommand
    {
        $position = $this->session?->positionAt($this->turns->now) ?? 0.0;

        return new ReportPartyPlaybackCommand(
            $this->sessionId(),
            $userId,
            'phone',
            null,
            SyncHealth::InSync,
            position: $position,
            drift: 0.0,
        );
    }

    private function beforeRead(): void
    {
        if ($this->readHook !== null) {
            ($this->readHook)();
        }
    }

    private function sessionId(): Uuid
    {
        return $this->session?->getId() ?? self::fail('No party is stored.');
    }
}

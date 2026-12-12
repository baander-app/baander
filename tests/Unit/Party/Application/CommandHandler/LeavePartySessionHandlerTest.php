<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\CommandHandler\LeavePartySessionHandler;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyParticipantState;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A leave runs in one transaction that starts by locking the party, and the room hears of it
 * after the commit. The ports here keep the party and its participations in memory: a read hands
 * out a copy, so only what the handler saves is stored. The party clock stands five minutes after
 * the host joined, and every live member's player reported recently enough to count as present.
 */
final class LeavePartySessionHandlerTest extends TestCase
{
    private ?SyncedPartySession $session = null;
    private InMemoryPartyParticipants $participants;
    private bool $inTransaction = false;
    private bool $locked = false;
    /** @var list<object> */
    private array $dispatched = [];
    private PartySettings $settings;
    private LeavePartySessionHandler $handler;

    protected function setUp(): void
    {
        $this->participants = new InMemoryPartyParticipants(function (): void {
            self::assertTrue($this->locked, 'Participation is decided under the party\'s lock.');
        });

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('lockByUuid')->willReturnCallback(function (Uuid $id): ?SyncedPartySession {
            self::assertTrue($this->inTransaction, 'The party is locked inside the transaction.');
            $this->locked = true;

            return $this->session?->getId()->equals($id) === true
                ? SyncedPartySession::reconstitute(clone $this->session->getState())
                : null;
        });
        $sessions->method('save')->willReturnCallback(function (SyncedPartySession $session): void {
            self::assertTrue($this->locked, 'The party changes under its lock.');
            $this->session = $session;
        });

        $transaction = $this->createStub(TransactionPortInterface::class);
        $transaction->method('run')->willReturnCallback(function (callable $operation): mixed {
            $this->inTransaction = true;
            try {
                return $operation();
            } finally {
                $this->inTransaction = false;
                $this->locked = false;
            }
        });

        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): object {
            self::assertFalse($this->inTransaction, 'The room hears of the leave after the commit.');
            if ($event instanceof MemberLeft) {
                self::assertFalse(
                    $this->participants->stored($event->getUserId(), $event->getSessionId())?->isLive(),
                    'The participation has ended when the room hears of the leave.',
                );
            }
            $this->dispatched[] = $event;

            return $event;
        });

        $turns = new PartyTurns(new DateTimeImmutable('2026-01-01T10:05:00+00:00'));
        $this->settings = new PartySettings();
        $this->handler = new LeavePartySessionHandler(
            $turns->timelines($sessions, new PartyMemberService($this->participants), $transaction, $events, $this->settings->hosting()),
        );
    }

    /** @return iterable<string, array{?LeaveReason}> how the user's earlier participation ended, or null when they never took part */
    public static function nonMembers(): iterable
    {
        yield 'a user who never took part' => [null];
        yield 'a user who left already' => [LeaveReason::Left];
        yield 'a user who was removed' => [LeaveReason::Removed];
    }

    #[DataProvider('nonMembers')]
    public function testALeaveByAUserWhoIsNotAMemberChangesNothingAndTellsNobody(?LeaveReason $leftBefore): void
    {
        $host = Uuid::v4();
        $user = Uuid::v4();
        $this->party($host, guests: [Uuid::v4()]);
        if ($leftBefore !== null) {
            $this->participate($user, joinedAfterMinutes: 5, left: $leftBefore);
        }
        $before = $this->states();

        ($this->handler)(new LeavePartySessionCommand($user, $this->sessionId()));

        self::assertEquals($before, $this->states(), 'An earlier leave keeps its time and reason.');
        self::assertTrue($this->session?->isHostedBy($host));
        self::assertTrue($this->session->isActive());
        self::assertSame([], $this->dispatched);
    }

    public function testAMembersLeaveEndsTheirParticipationAndTellsTheRoomOnce(): void
    {
        $host = Uuid::v4();
        $guest = Uuid::v4();
        $this->party($host, guests: [$guest]);

        ($this->handler)(new LeavePartySessionCommand($guest, $this->sessionId()));

        $left = $this->participants->stored($guest, $this->sessionId());
        self::assertNotNull($left, 'The participation stays as the record that the member took part.');
        self::assertNotNull($left->getLeftAt());
        self::assertSame(LeaveReason::Left, $left->getLeaveReason());
        self::assertSame([$host->toString()], $this->liveUsers());
        self::assertTrue($this->session?->isHostedBy($host));
        $this->assertOnlyMemberLeft($guest);
    }

    public function testAMemberOfAnEndedPartyWhoLeavesItIsRecordedAsLeftAndTheRoomHearsOfIt(): void
    {
        $host = Uuid::v4();
        $guest = Uuid::v4();
        $this->party($host, guests: [$guest]);
        $this->endParty();

        ($this->handler)(new LeavePartySessionCommand($guest, $this->sessionId()));

        $left = $this->participants->stored($guest, $this->sessionId());
        self::assertNotNull($left);
        self::assertSame(LeaveReason::Left, $left->getLeaveReason(), 'Leaving an ended party replaces the party-ended reason.');
        self::assertFalse($left->isMember());
        self::assertSame(LeaveReason::PartyEnded, $this->participants->stored($host, $this->sessionId())?->getLeaveReason());
        self::assertTrue($this->session?->isHostedBy($host));
        $this->assertOnlyMemberLeft($guest, partyRuns: false);
    }

    public function testAHostWhoLeavesHandsThePartyToTheEarliestJoinedMember(): void
    {
        $host = Uuid::v4();
        [$latest, $earliest, $middle] = [Uuid::v4(), Uuid::v4(), Uuid::v4()];
        // Stored out of joining order, so the handler has to compare the joining times.
        $this->party($host, guests: [$latest, $earliest, $middle], joinedAfterMinutes: [3, 1, 2]);
        // Joined before every guest but has left: only a live participant can take over.
        $this->participate(Uuid::v4(), joinedAfterMinutes: 0, left: LeaveReason::Left);

        ($this->handler)(new LeavePartySessionCommand($host, $this->sessionId()));

        self::assertTrue($this->session?->isHostedBy($earliest), 'The session names the earliest-joined member as its host.');
        self::assertTrue($this->session->isActive());
        self::assertSame(
            [$latest->toString(), $earliest->toString(), $middle->toString()],
            $this->liveUsers(),
        );
        self::assertSame(LeaveReason::Left, $this->participants->stored($host, $this->sessionId())?->getLeaveReason());
        $this->assertOnlyMemberLeft($host);
    }

    public function testAHostWhoLeavesHandsThePartyToTheEarliestJoinedMemberWhoMayHost(): void
    {
        $host = Uuid::v4();
        [$earliest, $next] = [Uuid::v4(), Uuid::v4()];
        $this->party($host, guests: [$earliest, $next]);
        $this->settings->setForUser($earliest, PartySettingDefinitions::MAY_HOST, false);

        ($this->handler)(new LeavePartySessionCommand($host, $this->sessionId()));

        self::assertTrue($this->session?->isHostedBy($next), 'A member who may not host is passed over.');
        self::assertTrue($this->session->isActive());
    }

    public function testAHostWhoLeavesAStoppedPartyWhereNobodyMayHostEndsIt(): void
    {
        $host = Uuid::v4();
        $guest = Uuid::v4();
        $this->party($host, guests: [$guest]);
        $this->settings->setForUser($guest, PartySettingDefinitions::MAY_HOST, false);

        ($this->handler)(new LeavePartySessionCommand($host, $this->sessionId()));

        self::assertFalse($this->session?->isActive(), 'Without anyone to host it, a party that plays nothing ends.');
        self::assertSame(LeaveReason::PartyEnded, $this->participants->stored($guest, $this->sessionId())?->getLeaveReason());
    }

    public function testTheLastMemberToLeaveEndsThePartyAfterLeavingIt(): void
    {
        $host = Uuid::v4();
        $this->party($host, guests: []);

        ($this->handler)(new LeavePartySessionCommand($host, $this->sessionId()));

        self::assertSame([], $this->liveUsers());
        self::assertSame(LeaveReason::Left, $this->participants->stored($host, $this->sessionId())?->getLeaveReason());
        self::assertFalse($this->session?->isActive(), 'A party without members ends.');
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());
        self::assertSame([MemberLeft::class, PartyTimelineChanged::class, PartySessionEnded::class], array_map(get_class(...), $this->dispatched));
        [$left, , $ended] = $this->dispatched;
        self::assertInstanceOf(MemberLeft::class, $left);
        self::assertTrue($left->getUserId()->equals($host));
        self::assertInstanceOf(PartySessionEnded::class, $ended);
        self::assertTrue($ended->getSessionId()->equals($this->sessionId()));
        self::assertTrue($ended->getHostUserId()->equals($host));
    }

    public function testALeaveOfAPartyThatDoesNotExistDoesNothing(): void
    {
        ($this->handler)(new LeavePartySessionCommand(Uuid::v4(), Uuid::v4()));

        self::assertSame([], $this->dispatched);
    }

    /**
     * Stores a party whose host joined first.
     *
     * @param list<Uuid> $guests
     * @param list<int>  $joinedAfterMinutes each guest's joining time after the host's; one minute apart in the given order when empty
     */
    private function party(Uuid $host, array $guests, array $joinedAfterMinutes = []): void
    {
        $this->session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $this->participate($host, 0);
        foreach ($guests as $index => $guest) {
            $this->participate($guest, $joinedAfterMinutes[$index] ?? $index + 1);
        }
    }

    private function participate(Uuid $userId, int $joinedAfterMinutes, ?LeaveReason $left = null): void
    {
        $joinedAt = new DateTimeImmutable('2026-01-01T10:00:00+00:00')->modify('+' . $joinedAfterMinutes . ' minutes');
        $this->participants->put(PartyParticipant::reconstitute(new PartyParticipantState(
            id: Uuid::v4(),
            publicId: new PublicId(),
            userId: $userId,
            sessionId: $this->sessionId(),
            joinedAt: $joinedAt,
            leftAt: $left === null ? null : $joinedAt->modify('+30 seconds'),
            leaveReason: $left,
            leaseExpiresAt: $left === null ? $joinedAt->modify('+1 hour') : null,
            updatedAt: $joinedAt,
        )));
    }

    /** Ends the stored party the way ending it does: every live participation ends with it. */
    private function endParty(): void
    {
        $this->session?->endSession();
        foreach ($this->participants->inSession($this->sessionId()) as $participation) {
            if ($participation->isLive()) {
                $participation->leave(LeaveReason::PartyEnded);
                $this->participants->put($participation);
            }
        }
    }

    private function sessionId(): Uuid
    {
        return $this->session?->getId() ?? self::fail('No party is stored.');
    }

    /** @return list<string> the IDs of the users who take part live, in storing order */
    private function liveUsers(): array
    {
        return array_values(array_map(
            static fn (PartyParticipant $participation): string => $participation->getUserId()->toString(),
            array_filter(
                $this->participants->inSession($this->sessionId()),
                static fn (PartyParticipant $participation): bool => $participation->isLive(),
            ),
        ));
    }

    /** @return list<PartyParticipantState> every stored participation's state */
    private function states(): array
    {
        return array_map(
            static fn (PartyParticipant $participation): PartyParticipantState => $participation->getState(),
            $this->participants->inSession($this->sessionId()),
        );
    }

    /** The room hears that the member left, and, while the party runs, that its timeline changed. */
    private function assertOnlyMemberLeft(Uuid $userId, bool $partyRuns = true): void
    {
        self::assertSame(
            $partyRuns ? [MemberLeft::class, PartyTimelineChanged::class] : [MemberLeft::class],
            array_map(get_class(...), $this->dispatched),
        );
        $event = $this->dispatched[0];
        self::assertInstanceOf(MemberLeft::class, $event);
        self::assertTrue($event->getSessionId()->equals($this->sessionId()));
        self::assertTrue($event->getUserId()->equals($userId));
    }
}

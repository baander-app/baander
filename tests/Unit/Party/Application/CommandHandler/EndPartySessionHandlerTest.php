<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\EndPartySessionCommand;
use App\Party\Application\CommandHandler\EndPartySessionHandler;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\CollectedAdministratorActions;
use App\Tests\Unit\Party\Application\PartyAuditLog;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Ending a party runs in one transaction that starts by locking the party, and the room hears
 * of it after the commit. The ports here keep the party and its participations in memory: a read
 * hands out a copy, so only what the handler saves is stored. A user takes part live in one party
 * at a time, so a participation the end left open would keep its user out of every other party.
 * An administrator ends a party they take no part in, and the log names them.
 */
final class EndPartySessionHandlerTest extends TestCase
{
    private ?SyncedPartySession $session = null;
    private InMemoryPartyParticipants $participants;
    private Uuid $host;
    private Uuid $guest;
    private Uuid $leaver;
    private bool $inTransaction = false;
    private bool $locked = false;
    private bool $saved = false;
    /** @var list<object> */
    private array $dispatched = [];
    private PartyAuditLog $log;
    private CollectedAdministratorActions $actions;
    private EndPartySessionHandler $handler;

    protected function setUp(): void
    {
        [$this->host, $this->guest, $this->leaver] = [Uuid::v4(), Uuid::v4(), Uuid::v4()];
        $this->session = SyncedPartySession::create($this->host, PartyKind::WatchParty);
        $this->participants = new InMemoryPartyParticipants(function (): void {
            self::assertTrue($this->locked, 'Participations change under the party\'s lock.');
        });
        foreach ([$this->host, $this->guest] as $user) {
            $this->participants->put(PartyParticipant::join($user, $this->sessionId()));
        }
        $left = PartyParticipant::join($this->leaver, $this->sessionId());
        $left->leave(LeaveReason::Left);
        $this->participants->put($left);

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
            $this->saved = true;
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
            self::assertFalse($this->inTransaction, 'The room hears of the end after the commit.');
            $this->dispatched[] = $event;

            return $event;
        });

        $turns = new PartyTurns(new DateTimeImmutable());
        $this->log = new PartyAuditLog();
        $this->actions = new CollectedAdministratorActions();
        $this->handler = new EndPartySessionHandler(
            $turns->timelines($sessions, new PartyMemberService($this->participants), $transaction, $events, new PartySettings()->hosting()),
            $this->actions,
            $this->log,
        );
    }

    public function testTheHostEndsThePartyAndEveryLiveParticipationEndsWithIt(): void
    {
        $elsewhere = PartyParticipant::join($this->guest, Uuid::v4());
        $this->participants->put($elsewhere);

        ($this->handler)(new EndPartySessionCommand($this->sessionId(), $this->host));

        self::assertFalse($this->session?->isActive());
        self::assertSame(PlaybackState::Stopped, $this->session->getPlaybackState());
        foreach ([$this->host, $this->guest] as $user) {
            $participation = $this->participants->stored($user, $this->sessionId());
            self::assertNotNull($participation, 'An ended participation stays stored.');
            self::assertNotNull($participation->getLeftAt());
            self::assertSame(LeaveReason::PartyEnded, $participation->getLeaveReason());
        }
        self::assertSame(LeaveReason::Left, $this->participants->stored($this->leaver, $this->sessionId())?->getLeaveReason(), 'An earlier leave keeps its reason.');
        self::assertTrue($this->participants->stored($this->guest, $elsewhere->getSessionId())?->isLive(), 'Another party\'s participation stays live.');

        self::assertSame([PartyTimelineChanged::class, PartySessionEnded::class], array_map(get_class(...), $this->dispatched));
        $ended = $this->dispatched[1];
        self::assertInstanceOf(PartySessionEnded::class, $ended);
        self::assertTrue($ended->getSessionId()->equals($this->sessionId()));
        self::assertTrue($ended->getHostUserId()->equals($this->host));
        self::assertSame([[], []], [$this->log->records, $this->actions->records], 'The host\'s end is no administrator\'s action.');
    }

    public function testAnAdministratorWhoTakesNoPartEndsThePartyOnceAndTheLogAndTheRecordNameThem(): void
    {
        $administrator = Uuid::v4();

        ($this->handler)(new EndPartySessionCommand($this->sessionId(), $administrator, byAdministrator: true));
        ($this->handler)(new EndPartySessionCommand($this->sessionId(), $administrator, byAdministrator: true));

        self::assertFalse($this->session?->isActive());
        foreach ([$this->host, $this->guest] as $user) {
            self::assertSame(LeaveReason::PartyEnded, $this->participants->stored($user, $this->sessionId())?->getLeaveReason());
        }
        self::assertSame([PartyTimelineChanged::class, PartySessionEnded::class], array_map(get_class(...), $this->dispatched), 'The second end finds the party ended and changes nothing.');
        self::assertSame(
            [['notice', 'An administrator ended a party.', ['actor' => $administrator->toString(), 'party' => $this->session->getPublicId()->toString()]]],
            $this->log->records,
        );
        self::assertSame(
            [[AdministratorAction::PartyEnded, $administrator->toString(), $this->host->toString(), $this->session->getPublicId()->toString(), []]],
            $this->actions->records,
        );
    }

    public function testTheConsoleEndsThePartyAsAnAdministratorAndTheLogAndTheRecordNameTheConsole(): void
    {
        ($this->handler)(new EndPartySessionCommand($this->sessionId(), null, byAdministrator: true));

        self::assertFalse($this->session?->isActive());
        self::assertSame(0, $this->liveParticipations());
        self::assertSame(['cli', 'cli'], [$this->log->records[0][2]['actor'] ?? null, $this->actions->records[0][1] ?? null]);
    }

    public function testWithoutAUserOnlyAnAdministratorEndsTheParty(): void
    {
        try {
            ($this->handler)(new EndPartySessionCommand($this->sessionId(), null));
            self::fail('Ending the party was not refused.');
        } catch (AccessDeniedException) {
        }

        self::assertTrue($this->session?->isActive());
        self::assertSame(2, $this->liveParticipations());
        self::assertSame([], $this->dispatched);
        self::assertSame([[], []], [$this->log->records, $this->actions->records]);
    }

    public function testNoOpWhenSessionNotFound(): void
    {
        ($this->handler)(new EndPartySessionCommand(Uuid::v4(), $this->host));

        self::assertFalse($this->saved);
        self::assertTrue($this->session?->isActive());
        self::assertSame(2, $this->liveParticipations());
        self::assertSame([], $this->dispatched);
    }

    public function testAMemberWhoIsNotTheHostIsForbiddenToEndThePartyAndItStaysActive(): void
    {
        try {
            ($this->handler)(new EndPartySessionCommand($this->sessionId(), $this->guest));
            self::fail('Ending the party was not refused.');
        } catch (AccessDeniedException) {
        }

        self::assertFalse($this->saved);
        self::assertTrue($this->session?->isActive());
        self::assertSame(2, $this->liveParticipations(), 'Every participation stays live.');
        self::assertSame([], $this->dispatched);
    }

    private function liveParticipations(): int
    {
        return count(array_filter(
            $this->participants->inSession($this->sessionId()),
            static fn (PartyParticipant $participation): bool => $participation->isLive(),
        ));
    }

    private function sessionId(): Uuid
    {
        return $this->session?->getId() ?? self::fail('No party is stored.');
    }
}

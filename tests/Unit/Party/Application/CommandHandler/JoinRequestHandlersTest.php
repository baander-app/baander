<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\AnswerJoinRequestCommand;
use App\Party\Application\Command\AskToJoinPartyCommand;
use App\Party\Application\Command\CancelJoinRequestCommand;
use App\Party\Application\Command\RemovePartyMemberCommand;
use App\Party\Application\CommandHandler\AnswerJoinRequestHandler;
use App\Party\Application\CommandHandler\AskToJoinPartyHandler;
use App\Party\Application\CommandHandler\CancelJoinRequestHandler;
use App\Party\Application\CommandHandler\RemovePartyMemberHandler;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Event\PartyJoinRequested;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Port\AdministratorAction;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\CollectedAdministratorActions;
use App\Tests\Unit\Party\Application\PartyAuditLog;
use App\Tests\Unit\Party\Application\PartyGuests;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Asking to join, answering a request and removing a member are turns on the party, each in one
 * transaction that starts by locking it. The ports here keep in memory a running jam with room
 * for three, whose host and guest take part; the asker and the outsider are users who do not.
 */
final class JoinRequestHandlersTest extends TestCase
{
    private ?SyncedPartySession $session = null;
    private PartyGuests $guests;
    private PartyTurns $turns;
    private PartySettings $settings;
    private InMemoryPartyParticipants $participants;
    private bool $inTransaction = false;
    private bool $locked = false;
    /** @var list<array{object, bool}> each dispatched event, and whether it left inside the transaction */
    private array $dispatched = [];
    private AskToJoinPartyHandler $ask;
    private CancelJoinRequestHandler $cancel;
    private AnswerJoinRequestHandler $answer;
    private RemovePartyMemberHandler $remove;
    private PartyAuditLog $log;
    private CollectedAdministratorActions $actions;

    protected function setUp(): void
    {
        $this->turns = new PartyTurns(new DateTimeImmutable('2026-12-12T20:00:00+00:00'));
        $this->settings = new PartySettings();
        $host = Uuid::v4();
        $this->session = SyncedPartySession::create($host, PartyKind::Jam, maxMembers: 3);
        $sessionId = $this->session->getId();
        $this->guests = new PartyGuests(['host', 'guest', 'asker', 'outsider'], $sessionId, function (): void {
            self::assertTrue($this->locked, 'Who may come in is read and written under the party\'s lock.');
        });
        $this->guests->userIds['host'] = $host;
        $this->guests->invite('host');
        $this->guests->invite('guest');
        $this->participants = new InMemoryPartyParticipants();
        $this->participants->put(PartyParticipant::join($host, $sessionId, $this->turns->now));
        $this->participants->put(PartyParticipant::join($this->guests->userIds['guest'], $sessionId, $this->turns->now));

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('lockByUuid')->willReturnCallback(function (Uuid $id): ?SyncedPartySession {
            self::assertTrue($this->inTransaction, 'The party is locked inside the transaction.');
            $this->locked = true;
            $this->guests->locks[] = ['party', ''];

            return $this->session?->getId()->equals($id) === true
                ? SyncedPartySession::reconstitute(clone $this->session->getState())
                : null;
        });
        $sessions->method('save')->willReturnCallback(function (SyncedPartySession $session): void {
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
            $this->dispatched[] = [$event, $this->inTransaction];

            return $event;
        });

        $members = new PartyMemberService($this->participants);
        $timelines = $this->turns->timelines($sessions, $members, $transaction, $events, $this->settings->hosting());
        $guestList = $this->guests->guestList($events);
        $requests = $this->guests->requestStore();
        $this->ask = new AskToJoinPartyHandler($timelines, $requests, $guestList, $this->guests->userLocks(), $this->settings->limits(), $events);
        $this->cancel = new CancelJoinRequestHandler($timelines, $guestList, $requests, $events);
        $this->answer = new AnswerJoinRequestHandler($timelines, $guestList, $members, $this->settings->limits(), $events);
        $this->log = new PartyAuditLog();
        $this->actions = new CollectedAdministratorActions();
        $this->remove = new RemovePartyMemberHandler($timelines, $guestList, $this->actions, $this->log);
    }

    public function testAUserWhoAsksWaitsFifteenMinutesAndTheHostHearsOfItAfterTheCommit(): void
    {
        ($this->ask)($this->asking('asker'));

        self::assertSame(['asker'], $this->guests->requestNames());
        $request = $this->guests->requests[$this->guests->userIds['asker']->toString()];
        self::assertEquals($this->turns->now, $request->getCreatedAt());
        self::assertEquals($this->turns->now->modify('+15 minutes'), $request->lapsesAt());
        self::assertSame([['party', ''], ['reference', 'asker']], $this->guests->locks, 'The asker\'s row is locked after the party\'s, before the request is written.');
        self::assertSame([[PartyJoinRequested::class, false]], $this->events());
    }

    public function testAskingAgainWhileTheRequestIsPendingKeepsItAndTellsNobodyAgain(): void
    {
        $asked = $this->turns->now->modify('-10 minutes');
        $this->guests->ask('asker', $asked);

        ($this->ask)($this->asking('asker'));

        self::assertEquals($asked, $this->guests->requests[$this->guests->userIds['asker']->toString()]->getCreatedAt());
        self::assertSame([], $this->dispatched);
    }

    public function testALapsedRequestGivesWayToANewOne(): void
    {
        $this->guests->ask('asker', $this->turns->now->modify('-15 minutes'));

        ($this->ask)($this->asking('asker'));

        self::assertEquals($this->turns->now, $this->guests->requests[$this->guests->userIds['asker']->toString()]->getCreatedAt());
        self::assertSame([[PartyJoinRequested::class, false]], $this->events());
    }

    /** @return iterable<string, array{string}> */
    public static function usersWhoNeedNotAsk(): iterable
    {
        yield 'a member' => ['guest'];
        yield 'an invited user' => ['outsider'];
    }

    #[DataProvider('usersWhoNeedNotAsk')]
    public function testAUserWhoMayAlreadyJoinAsksForNothing(string $name): void
    {
        $this->guests->invite('outsider');

        ($this->ask)($this->asking($name));

        self::assertSame([], $this->guests->requestNames());
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{BarSource, PartyRefusal}> */
    public static function bars(): iterable
    {
        yield 'a declined request' => [BarSource::DeclinedByHost, PartyRefusal::Declined];
        yield 'a removal by the host' => [BarSource::RemovedByHost, PartyRefusal::RemovedByHost];
        yield 'a removal by an administrator' => [BarSource::RemovedByAdministrator, PartyRefusal::RemovedByAdministrator];
    }

    #[DataProvider('bars')]
    public function testABarredUserCannotAsk(BarSource $source, PartyRefusal $refusal): void
    {
        $this->guests->bar('asker', $source);

        $refused = $this->refusalOf(fn () => ($this->ask)($this->asking('asker')));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame($refusal, $refused->refusal);
        self::assertSame([], $this->guests->requestNames());
        self::assertSame([], $this->dispatched);
    }

    public function testNobodyAsksToJoinAnEndedParty(): void
    {
        $this->session?->endSession();

        $refused = $this->refusalOf(fn () => ($this->ask)($this->asking('asker')));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::Ended, $refused->refusal);
        self::assertSame([], $this->guests->requestNames());
    }

    public function testNobodyAsksWhilePartiesAreSwitchedOff(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);

        $refused = $this->refusalOf(fn () => ($this->ask)($this->asking('asker')));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::SwitchedOff, $refused->refusal);
        self::assertSame([], $this->guests->requestNames());
    }

    public function testAnAccountDeletedBeforeItsRowIsLockedAsksForNothing(): void
    {
        $this->guests->gone[$this->guests->userIds['asker']->toString()] = true;

        $refused = $this->refusalOf(fn () => ($this->ask)($this->asking('asker')));

        self::assertSame(AccessDeniedException::class, $refused::class);
        self::assertSame([], $this->guests->requestNames());
        self::assertSame([], $this->dispatched);
    }

    public function testAnAskToAPartyThatDoesNotExistAnswersAsAnyMissingResource(): void
    {
        $this->session = null;

        self::assertSame(PartyNotFoundException::class, $this->refusalOf(fn () => ($this->ask)($this->asking('asker')))::class);
    }

    public function testTheAskerCancelsAndTheHostHearsOfItAfterTheCommit(): void
    {
        $this->guests->ask('asker', $this->turns->now->modify('-1 minute'));

        ($this->cancel)(new CancelJoinRequestCommand($this->guests->sessionId, $this->guests->userIds['asker']));

        self::assertSame([], $this->guests->requestNames());
        self::assertSame([[PartyJoinRequestSettled::class, false]], $this->events());
        self::assertSame(JoinRequestOutcome::Cancelled, $this->settled()->getOutcome());
    }

    public function testCancellingWithoutAPendingRequestChangesNothing(): void
    {
        $this->guests->ask('asker', $this->turns->now->modify('-20 minutes'));

        ($this->cancel)(new CancelJoinRequestCommand($this->guests->sessionId, $this->guests->userIds['asker']));
        ($this->cancel)(new CancelJoinRequestCommand($this->guests->sessionId, $this->guests->userIds['outsider']));

        self::assertSame([], $this->guests->requestNames(), 'The lapsed request is deleted.');
        self::assertSame([], $this->dispatched);
    }

    public function testTheHostAdmitsARequestAsAnInvitationTheAskerHearsOf(): void
    {
        $this->guests->ask('asker', $this->turns->now->modify('-1 minute'));

        ($this->answer)($this->answering('asker', admit: true));

        self::assertSame([], $this->guests->requestNames());
        self::assertSame(['host', 'guest', 'asker'], $this->guests->invitedNames());
        self::assertSame([[PartyInvitationIssued::class, true], [PartyJoinRequestSettled::class, false]], $this->events());
        self::assertSame(JoinRequestOutcome::Admitted, $this->settled()->getOutcome());
        self::assertSame([['party', ''], ['reference', 'asker']], $this->guests->locks);
    }

    public function testAFullPartyAdmitsNobodyAndTheRequestStaysPending(): void
    {
        $this->participants->put(PartyParticipant::join(Uuid::v4(), $this->guests->sessionId, $this->turns->now));
        $this->guests->ask('asker', $this->turns->now->modify('-1 minute'));

        $refused = $this->refusalOf(fn () => ($this->answer)($this->answering('asker', admit: true)));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::Full, $refused->refusal);
        self::assertSame(['asker'], $this->guests->requestNames());
        self::assertSame(['host', 'guest'], $this->guests->invitedNames());
    }

    public function testTheHostDeclinesARequestAndABarKeepsTheAskerFromAskingAgain(): void
    {
        $this->guests->ask('asker', $this->turns->now->modify('-1 minute'));

        ($this->answer)($this->answering('asker', admit: false));

        self::assertSame([], $this->guests->requestNames());
        self::assertSame(['asker' => 'declined_by_host'], $this->guests->barSources());
        self::assertSame([[PartyJoinRequestSettled::class, false]], $this->events());
        self::assertSame(JoinRequestOutcome::Declined, $this->settled()->getOutcome());

        $refused = $this->refusalOf(fn () => ($this->ask)($this->asking('asker')));
        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::Declined, $refused->refusal);
    }

    /** @return iterable<string, array{string, string, bool, class-string<\Throwable>, string}> the caller, the named user, whether the request lapsed, the refusal and its message */
    public static function refusedAnswers(): iterable
    {
        yield 'a member who is not the host' => ['guest', 'asker', false, AccessDeniedException::class, 'Only the host may answer requests to join.'];
        yield 'a user who never asked' => ['host', 'outsider', false, NotFoundException::class, 'No pending request to join from this user.'];
        yield 'a lapsed request' => ['host', 'asker', true, NotFoundException::class, 'No pending request to join from this user.'];
        yield 'an unknown user' => ['host', 'unknown', false, NotFoundException::class, 'User not found.'];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('refusedAnswers')]
    public function testARefusedAnswerAdmitsNobody(string $by, string $user, bool $lapsed, string $refusal, string $message): void
    {
        $this->guests->ask('asker', $this->turns->now->modify($lapsed ? '-15 minutes' : '-1 minute'));

        foreach ([true, false] as $admit) {
            $refused = $this->refusalOf(fn () => ($this->answer)($this->answering($user, $admit, by: $by)));

            self::assertSame($refusal, $refused::class);
            self::assertSame($message, $refused->getMessage());
        }
        self::assertSame(['host', 'guest'], $this->guests->invitedNames());
        self::assertSame([], $this->guests->barSources());
        self::assertSame([], $this->dispatched);
    }

    public function testNoRequestIsAnsweredOnceThePartyEnded(): void
    {
        $this->guests->ask('asker', $this->turns->now->modify('-1 minute'));
        $this->session?->endSession();

        $refused = $this->refusalOf(fn () => ($this->answer)($this->answering('asker', admit: true)));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::Ended, $refused->refusal);
    }

    /** @return iterable<string, array{bool, string, LeaveReason}> whether an administrator removes, and the bar and leave reason */
    public static function removals(): iterable
    {
        yield 'by the host' => [false, 'removed_by_host', LeaveReason::Removed];
        yield 'by an administrator' => [true, 'removed_by_administrator', LeaveReason::RemovedByAdministrator];
    }

    #[DataProvider('removals')]
    public function testARemovedMemberLeavesLosesTheInvitationAndIsBarred(bool $byAdministrator, string $bar, LeaveReason $reason): void
    {
        $revision = $this->session?->getRevision();

        ($this->remove)($this->removing('guest', $byAdministrator));

        $participant = $this->participants->stored($this->guests->userIds['guest'], $this->guests->sessionId);
        self::assertFalse($participant->isLive());
        self::assertSame($reason, $participant->getLeaveReason());
        self::assertSame(['host'], $this->guests->invitedNames());
        self::assertSame(['guest' => $bar], $this->guests->barSources());
        self::assertSame([[MemberLeft::class, false], [PartyTimelineChanged::class, false]], $this->events());
        self::assertGreaterThan($revision, $this->session?->getRevision(), 'The room reads the members changed.');
    }

    public function testAnAdministratorsRemovalIsLoggedAndRecordedWithTheAdministratorAndTheHostsIsNot(): void
    {
        $administrator = Uuid::v4();

        ($this->remove)($this->removing('guest'));
        ($this->remove)(new RemovePartyMemberCommand($this->guests->sessionId, $administrator, $this->guests->publicIds['outsider'], byAdministrator: true));

        self::assertSame(
            [[
                'notice',
                'An administrator removed a user from a party.',
                [
                    'actor' => $administrator->toString(),
                    'party' => $this->session?->getPublicId()->toString(),
                    'user' => $this->guests->publicIds['outsider']->toString(),
                    'member' => false,
                ],
            ]],
            $this->log->records,
        );
        self::assertSame(
            [[
                AdministratorAction::PartyMemberRemoved,
                $administrator->toString(),
                $this->guests->userIds['outsider']->toString(),
                $this->session?->getPublicId()->toString(),
                ['member' => false],
            ]],
            $this->actions->records,
        );
    }

    public function testTheConsoleRemovesAMemberAsAnAdministrator(): void
    {
        ($this->remove)(new RemovePartyMemberCommand($this->guests->sessionId, null, $this->guests->publicIds['guest'], byAdministrator: true));

        self::assertSame(LeaveReason::RemovedByAdministrator, $this->participants->stored($this->guests->userIds['guest'], $this->guests->sessionId)->getLeaveReason());
        self::assertSame(['guest' => 'removed_by_administrator'], $this->guests->barSources());
        self::assertSame(['cli', true], [$this->log->records[0][2]['actor'] ?? null, $this->log->records[0][2]['member'] ?? null]);
    }

    public function testWithoutAUserOnlyAnAdministratorRemovesAMember(): void
    {
        $refused = $this->refusalOf(fn () => ($this->remove)(new RemovePartyMemberCommand($this->guests->sessionId, null, $this->guests->publicIds['guest'])));

        self::assertInstanceOf(AccessDeniedException::class, $refused);
        self::assertTrue($this->participants->stored($this->guests->userIds['guest'], $this->guests->sessionId)->isLive());
        self::assertSame([], $this->guests->barSources());
        self::assertSame([], $this->dispatched);
        self::assertSame([], $this->log->records);
    }

    public function testAnAdministratorsBarOutlastsTheHostsRemoval(): void
    {
        $this->guests->bar('guest', BarSource::RemovedByAdministrator);

        ($this->remove)($this->removing('guest'));

        self::assertSame(['guest' => 'removed_by_administrator'], $this->guests->barSources());
    }

    public function testAnAdministratorsRemovalReplacesTheHostsBar(): void
    {
        $this->guests->bar('guest', BarSource::DeclinedByHost);

        ($this->remove)($this->removing('guest', byAdministrator: true));

        self::assertSame(['guest' => 'removed_by_administrator'], $this->guests->barSources());
    }

    public function testRemovingAUserWhoNeverJoinedOnlyWithdrawsTheInvitation(): void
    {
        $this->guests->invite('outsider');

        ($this->remove)($this->removing('outsider'));

        self::assertSame(['host', 'guest'], $this->guests->invitedNames());
        self::assertSame([], $this->guests->barSources());
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{string, string, class-string<\Throwable>, string}> the caller, the named user, the refusal and its message */
    public static function refusedRemovals(): iterable
    {
        yield 'the host names themself' => ['host', 'host', InvalidInputException::class, 'The host cannot remove themself. Leave the party instead.'];
        yield 'a member who is not the host' => ['guest', 'host', AccessDeniedException::class, 'Only the host may remove members.'];
        yield 'the host names an unknown user' => ['host', 'unknown', NotFoundException::class, 'User not found.'];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('refusedRemovals')]
    public function testARefusedRemovalRemovesNobody(string $by, string $user, string $refusal, string $message): void
    {
        $refused = $this->refusalOf(fn () => ($this->remove)(new RemovePartyMemberCommand(
            $this->guests->sessionId,
            $this->guests->userIds[$by],
            $this->guests->publicIds[$user],
        )));

        self::assertSame($refusal, $refused::class);
        self::assertSame($message, $refused->getMessage());
        self::assertSame(['host', 'guest'], $this->guests->invitedNames());
        self::assertSame([], $this->guests->barSources());
        self::assertSame([], $this->dispatched);
    }

    private function asking(string $name): AskToJoinPartyCommand
    {
        return new AskToJoinPartyCommand($this->guests->sessionId, $this->guests->userIds[$name]);
    }

    private function answering(string $user, bool $admit, string $by = 'host'): AnswerJoinRequestCommand
    {
        return new AnswerJoinRequestCommand($this->guests->sessionId, $this->guests->userIds[$by], $this->guests->publicIds[$user], $admit);
    }

    private function removing(string $user, bool $byAdministrator = false): RemovePartyMemberCommand
    {
        // An administrator acts from outside the party; the host is the actor otherwise.
        $actor = $byAdministrator ? Uuid::v4() : $this->guests->userIds['host'];

        return new RemovePartyMemberCommand($this->guests->sessionId, $actor, $this->guests->publicIds[$user], $byAdministrator);
    }

    /** @return list<array{class-string, bool}> each dispatched event's class, and whether it left inside the transaction */
    private function events(): array
    {
        return array_map(static fn (array $dispatched): array => [$dispatched[0]::class, $dispatched[1]], $this->dispatched);
    }

    private function settled(): PartyJoinRequestSettled
    {
        foreach ($this->dispatched as [$event]) {
            if ($event instanceof PartyJoinRequestSettled) {
                return $event;
            }
        }

        self::fail('No request was settled.');
    }

    private function refusalOf(\Closure $action): \Throwable
    {
        try {
            $action();
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $refused) {
            return $refused;
        }

        self::fail('The command was not refused.');
    }
}

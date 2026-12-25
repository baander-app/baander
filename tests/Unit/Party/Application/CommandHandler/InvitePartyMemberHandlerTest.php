<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\InvitePartyMemberCommand;
use App\Party\Application\CommandHandler\InvitePartyMemberHandler;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Domain\Event\PartyInvitationIssued;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\InvitationStanding;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartyGuests;
use App\Tests\Unit\Party\Application\PartySettings;
use App\Tests\Unit\Party\Application\PartyTurns;
use DateTimeImmutable;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An invitation is a turn on the party: it is written in one transaction that starts by locking
 * the party. The ports here keep in memory a running jam whose host takes part and holds the only
 * invitation, and who else may come in. The guest is a user who takes part but is not the host;
 * nobody has the unknown public ID.
 */
final class InvitePartyMemberHandlerTest extends TestCase
{
    private ?SyncedPartySession $session = null;
    private PartyGuests $guests;
    private PartyTurns $turns;
    private bool $inTransaction = false;
    private bool $locked = false;
    /** @var list<array{object, bool}> each dispatched event, and whether it left inside the transaction */
    private array $dispatched = [];
    private InvitePartyMemberHandler $handler;

    protected function setUp(): void
    {
        $this->turns = new PartyTurns(new DateTimeImmutable('2026-12-12T20:00:00+00:00'));
        $host = Uuid::v4();
        $this->session = SyncedPartySession::create($host, PartyKind::Jam);
        $this->guests = new PartyGuests(['host', 'guest', 'outsider'], $this->session->getId(), function (): void {
            self::assertTrue($this->locked, 'Who may come in changes under the party\'s lock.');
        });
        $this->guests->userIds['host'] = $host;
        $this->guests->invite('host');
        $participants = new InMemoryPartyParticipants();
        $participants->put(PartyParticipant::join($host, $this->session->getId(), $this->turns->now));
        $participants->put(PartyParticipant::join($this->guests->userIds['guest'], $this->session->getId(), $this->turns->now));

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('lockByUuid')->willReturnCallback(function (Uuid $id): ?SyncedPartySession {
            self::assertTrue($this->inTransaction, 'The party is locked inside the transaction.');
            $this->locked = true;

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

        $members = new PartyMemberService($participants);
        $this->handler = new InvitePartyMemberHandler(
            $this->turns->timelines($sessions, $members, $transaction, $events, new PartySettings()->hosting()),
            $this->guests->guestList($events),
            $events,
        );
    }

    public function testTheHostInvitesAUserWhoIsToldInsideTheTransaction(): void
    {
        ($this->handler)($this->invite(by: 'host', user: 'outsider'));

        self::assertSame(['host', 'outsider'], $this->guests->invitedNames());
        self::assertSame([['reference', 'outsider']], $this->guests->locks, 'The invitee\'s row is locked before the invitation is written.');
        self::assertCount(1, $this->dispatched);
        [$issued, $inside] = $this->dispatched[0];
        self::assertInstanceOf(PartyInvitationIssued::class, $issued);
        self::assertTrue($inside, 'The outbox takes the invitation\'s notification with the invitation.');
        self::assertTrue($issued->getUserId()->equals($this->guests->userIds['outsider']));
        self::assertTrue($issued->getSessionPublicId()->equals($this->session?->getPublicId()));
        self::assertSame(PartyKind::Jam, $issued->getKind());
        self::assertSame('Host', $issued->getHostName());
        self::assertFalse($issued->isAdmission());
    }

    public function testARepeatedInviteKeepsTheInvitationAndTellsNobodyAgain(): void
    {
        ($this->handler)($this->invite(by: 'host', user: 'outsider'));
        ($this->handler)($this->invite(by: 'host', user: 'outsider'));

        self::assertSame(['host', 'outsider'], $this->guests->invitedNames());
        self::assertCount(1, $this->dispatched);
    }

    public function testAnInviteAfterADeclineIsANewInvitationAndTellsTheUserAgain(): void
    {
        $this->guests->invite('outsider', InvitationStanding::Declined);

        ($this->handler)($this->invite(by: 'host', user: 'outsider'));

        self::assertSame(InvitationStanding::Open, $this->guests->invited[$this->guests->userIds['outsider']->toString()]);
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(PartyInvitationIssued::class, $this->dispatched[0][0]);
    }

    public function testAPartyWithAllItsInvitationsInvitesOnlyThoseWhoHoldOneOrAskedToJoin(): void
    {
        $this->fillInvitations();
        $this->guests->ask('guest', $this->turns->now);

        $refused = $this->refusalOf($this->invite(by: 'host', user: 'outsider'));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::InvitationsFull, $refused->refusal);
        self::assertCount(PartyGuestList::MAX_INVITATIONS, $this->guests->invited);
        self::assertSame([], $this->dispatched);

        ($this->handler)($this->invite(by: 'host', user: 'guest'));

        self::assertCount(PartyGuestList::MAX_INVITATIONS + 1, $this->guests->invited, 'Someone who asked to join is let in.');

        $this->guests->invite('guest', InvitationStanding::Declined);
        ($this->handler)($this->invite(by: 'host', user: 'guest'));

        self::assertSame(InvitationStanding::Open, $this->guests->invited[$this->guests->userIds['guest']->toString()], 'An invitation after a decline adds none.');
    }

    /** @return iterable<string, array{BarSource}> */
    public static function hostBars(): iterable
    {
        yield 'a declined request' => [BarSource::DeclinedByHost];
        yield 'a removal by the host' => [BarSource::RemovedByHost];
    }

    #[DataProvider('hostBars')]
    public function testTheHostsInvitationLiftsTheHostsBar(BarSource $source): void
    {
        $this->guests->bar('outsider', $source);

        ($this->handler)($this->invite(by: 'host', user: 'outsider'));

        self::assertSame([], $this->guests->barSources());
        self::assertSame(['host', 'outsider'], $this->guests->invitedNames());
    }

    public function testAnAdministratorsRemovalIsFinal(): void
    {
        $this->guests->bar('outsider', BarSource::RemovedByAdministrator);

        $refused = $this->refusalOf($this->invite(by: 'host', user: 'outsider'));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::InviteeRemovedByAdministrator, $refused->refusal);
        self::assertSame(['outsider' => 'removed_by_administrator'], $this->guests->barSources());
        self::assertSame(['host'], $this->guests->invitedNames());
        self::assertSame([], $this->dispatched);
    }

    public function testInvitingAUserWhoAskedAdmitsTheirRequest(): void
    {
        $this->guests->ask('outsider', $this->turns->now->modify('-5 minutes'));

        ($this->handler)($this->invite(by: 'host', user: 'outsider'));

        self::assertSame([], $this->guests->requestNames());
        self::assertSame(['host', 'outsider'], $this->guests->invitedNames());
        self::assertCount(2, $this->dispatched);
        [$issued, $inside] = $this->dispatched[0];
        self::assertInstanceOf(PartyInvitationIssued::class, $issued);
        self::assertTrue($inside);
        self::assertTrue($issued->isAdmission());
        [$settled, $inside] = $this->dispatched[1];
        self::assertInstanceOf(PartyJoinRequestSettled::class, $settled);
        self::assertFalse($inside, 'The requester hears the answer after the commit.');
        self::assertSame(JoinRequestOutcome::Admitted, $settled->getOutcome());
    }

    public function testALapsedRequestIsDeletedAndTheInvitationIsNoAdmission(): void
    {
        $this->guests->ask('outsider', $this->turns->now->modify('-16 minutes'));

        ($this->handler)($this->invite(by: 'host', user: 'outsider'));

        self::assertSame([], $this->guests->requestNames());
        self::assertCount(1, $this->dispatched);
        self::assertInstanceOf(PartyInvitationIssued::class, $this->dispatched[0][0]);
        self::assertFalse($this->dispatched[0][0]->isAdmission());
    }

    /** @return iterable<string, array{string, string, class-string<\Throwable>, string}> the caller, the named user, the refusal and its message */
    public static function refusals(): iterable
    {
        yield 'the host names themself' => ['host', 'host', InvalidInputException::class, 'The host cannot invite themself.'];
        yield 'the host names an unknown user' => ['host', 'unknown', NotFoundException::class, 'User not found.'];
        yield 'a user who is not the host names a user' => ['guest', 'outsider', AccessDeniedException::class, 'Only the host may manage the party\'s invitations.'];
        // Refused before the user is looked up, so the answer does not say whether the user exists.
        yield 'a user who is not the host names an unknown user' => ['guest', 'unknown', AccessDeniedException::class, 'Only the host may manage the party\'s invitations.'];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('refusals')]
    public function testARefusedInviteInvitesNobody(string $by, string $user, string $refusal, string $message): void
    {
        $refused = $this->refusalOf($this->invite($by, $user));

        self::assertSame($refusal, $refused::class);
        self::assertSame($message, $refused->getMessage());
        self::assertSame(['host'], $this->guests->invitedNames());
        self::assertSame([], $this->dispatched);
    }

    public function testAnInviteeDeletedAfterTheLookupIsAnUnknownUser(): void
    {
        $this->guests->gone[$this->guests->userIds['outsider']->toString()] = true;

        $refused = $this->refusalOf($this->invite(by: 'host', user: 'outsider'));

        self::assertSame(NotFoundException::class, $refused::class);
        self::assertSame('User not found.', $refused->getMessage());
        self::assertSame(['host'], $this->guests->invitedNames());
    }

    public function testAnInviteToAPartyThatDoesNotExistAnswersAsAnyMissingResource(): void
    {
        $this->session = null;

        $refused = $this->refusalOf($this->invite(by: 'host', user: 'outsider'));

        // The shared not-found outcome, translated with the key a route's notFound() uses, so a
        // refused caller reads exactly as for a missing party in every request language.
        self::assertInstanceOf(NotFoundException::class, $refused);
        self::assertInstanceOf(TranslatableInterface::class, $refused);
        self::assertSame('errors.not_found.resource', $refused->trans(new IdentityTranslator()));
        self::assertSame(PartyNotFoundException::class, $refused::class);
        self::assertSame('Resource not found.', $refused->getMessage());
        self::assertSame(['host'], $this->guests->invitedNames());
    }

    private function fillInvitations(): void
    {
        while (count($this->guests->invited) < PartyGuestList::MAX_INVITATIONS) {
            $this->guests->invited[Uuid::v4()->toString()] = InvitationStanding::Open;
        }
    }

    private function invite(string $by, string $user): InvitePartyMemberCommand
    {
        return new InvitePartyMemberCommand($this->guests->sessionId, $this->guests->userIds[$by], $this->guests->publicIds[$user]);
    }

    private function refusalOf(InvitePartyMemberCommand $command): \Throwable
    {
        try {
            ($this->handler)($command);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $refused) {
            return $refused;
        }

        self::fail('The invite was not refused.');
    }
}

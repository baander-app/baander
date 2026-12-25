<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\RevokePartyInvitationCommand;
use App\Party\Application\CommandHandler\RevokePartyInvitationHandler;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\LeaveReason;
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
 * A revoke is a turn on the party: it runs in one transaction that starts by locking the party,
 * and the room hears of a removed member after the commit. The ports here keep in memory which
 * users hold an invitation or a bar and the participations, live or ended; the host is invited
 * and takes part. Nobody has the unknown public ID.
 */
final class RevokePartyInvitationHandlerTest extends TestCase
{
    private const array USERS = ['host', 'guest', 'other'];

    private ?SyncedPartySession $session = null;
    private PartyGuests $guests;
    private InMemoryPartyParticipants $participants;
    /** @var array<string, Uuid> */
    private array $userIds = [];
    private Uuid $sessionId;
    private bool $inTransaction = false;
    private bool $locked = false;
    /** @var list<object> */
    private array $dispatched = [];
    private RevokePartyInvitationHandler $handler;

    protected function setUp(): void
    {
        $turns = new PartyTurns(new DateTimeImmutable());
        $this->session = SyncedPartySession::create(Uuid::v4(), PartyKind::WatchParty);
        $this->sessionId = $this->session->getId();
        $this->guests = new PartyGuests(self::USERS, $this->sessionId, function (): void {
            self::assertTrue($this->locked, 'Who may come in changes under the party\'s lock.');
        });
        $this->guests->userIds['host'] = $this->session->getHostUserId() ?? self::fail('The party has a host.');
        $this->userIds = $this->guests->userIds;
        $this->participants = new InMemoryPartyParticipants(function (): void {
            self::assertTrue($this->locked, 'Participation is decided under the party\'s lock.');
        });
        $this->stand('host', invited: true, joined: true);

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
            self::assertFalse($this->inTransaction, 'The room hears of the removed member after the commit.');
            $this->dispatched[] = $event;

            return $event;
        });

        $this->handler = new RevokePartyInvitationHandler(
            $turns->timelines($sessions, new PartyMemberService($this->participants), $transaction, $events, new PartySettings()->hosting()),
            $this->guests->guestList($events),
        );
    }

    /** @return iterable<string, array{bool, bool}> whether the user holds an invitation and whether they take part live */
    public static function standings(): iterable
    {
        yield 'never invited' => [false, false];
        yield 'invited, not joined' => [true, false];
        yield 'invited and joined' => [true, true];
        yield 'joined without an invitation' => [false, true];
    }

    #[DataProvider('standings')]
    public function testARevokedUserHoldsNoInvitationAndNoLiveParticipationAndTheRoomHearsOnlyOfARemovedMember(bool $invited, bool $joined): void
    {
        $this->stand('guest', $invited, $joined);
        $this->stand('other', invited: true, joined: true);

        ($this->handler)($this->revoke(by: 'host', user: 'guest'));

        self::assertSame(['host', 'other'], $this->guests->invitedNames());
        self::assertSame(['host', 'other'], $this->liveNames());
        if (!$joined) {
            self::assertNull($this->stored('guest'), 'A user who never took part gains no participation.');
            self::assertSame([], $this->guests->barSources(), 'Withdrawing an invitation bars nobody, so the user may still ask.');
            self::assertSame([], $this->dispatched);

            return;
        }
        $removed = $this->stored('guest');
        self::assertNotNull($removed, 'The participation stays as the record that the member took part.');
        self::assertNotNull($removed->getLeftAt());
        self::assertSame(LeaveReason::Removed, $removed->getLeaveReason());
        self::assertSame(['guest' => 'removed_by_host'], $this->guests->barSources());
        self::assertSame([MemberLeft::class, PartyTimelineChanged::class], array_map(static fn (object $event): string => $event::class, $this->dispatched));
        $left = $this->dispatched[0];
        self::assertInstanceOf(MemberLeft::class, $left);
        self::assertTrue($left->getSessionId()->equals($this->sessionId));
        self::assertTrue($left->getUserId()->equals($this->userIds['guest']));
    }

    public function testARevokeThatSparesMembersIsRefusedForAMemberAndWithdrawsAnyOtherInvitation(): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->stand('other', invited: true, joined: false);

        $refused = $this->refusalOf($this->revoke(by: 'host', user: 'guest', unlessJoined: true));

        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame(PartyRefusal::InviteeJoined, $refused->refusal);
        self::assertSame(['host', 'guest', 'other'], $this->guests->invitedNames());
        self::assertSame(['host', 'guest'], $this->liveNames());
        self::assertSame([], $this->guests->barSources());

        ($this->handler)($this->revoke(by: 'host', user: 'other', unlessJoined: true));

        self::assertSame(['host', 'guest'], $this->guests->invitedNames());
        self::assertSame([], $this->dispatched);
    }

    public function testRevokingAUserWhoLeftKeepsTheirLeaveAndTellsNobody(): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->leave('guest', LeaveReason::Left);
        $before = $this->stored('guest')?->getState();

        ($this->handler)($this->revoke(by: 'host', user: 'guest'));

        self::assertSame(['host'], $this->guests->invitedNames());
        self::assertEquals($before, $this->stored('guest')?->getState(), 'The earlier leave keeps its time and reason.');
        self::assertSame([], $this->guests->barSources());
        self::assertSame([], $this->dispatched);
    }

    public function testRevokingAMemberOfAnEndedPartyRecordsTheRemovalAndTellsTheRoom(): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->stand('other', invited: true, joined: true);
        $this->session?->endSession();
        foreach (self::USERS as $name) {
            $this->leave($name, LeaveReason::PartyEnded);
        }

        ($this->handler)($this->revoke(by: 'host', user: 'guest'));

        $removed = $this->stored('guest');
        self::assertNotNull($removed);
        self::assertSame(LeaveReason::Removed, $removed->getLeaveReason(), 'The removal replaces the party-ended reason.');
        self::assertFalse($removed->isMember());
        self::assertSame(LeaveReason::PartyEnded, $this->stored('other')?->getLeaveReason());
        self::assertSame(['host', 'other'], $this->guests->invitedNames());
        self::assertSame(['guest' => 'removed_by_host'], $this->guests->barSources());
        self::assertCount(1, $this->dispatched);
        $left = $this->dispatched[0];
        self::assertInstanceOf(MemberLeft::class, $left);
        self::assertTrue($left->getUserId()->equals($this->userIds['guest']));
    }

    /** @return iterable<string, array{string, string, class-string<\Throwable>, string}> the caller, the named user, the refusal and its message */
    public static function refusals(): iterable
    {
        yield 'the host names themself' => ['host', 'host', InvalidInputException::class, 'The host cannot revoke their own invitation.'];
        yield 'the host names an unknown user' => ['host', 'unknown', NotFoundException::class, 'User not found.'];
        yield 'a user who is not the host names a member' => ['guest', 'other', AccessDeniedException::class, 'Only the host may manage the party\'s invitations.'];
        // Refused before the user is looked up, so the answer does not say whether the user exists.
        yield 'a user who is not the host names an unknown user' => ['guest', 'unknown', AccessDeniedException::class, 'Only the host may manage the party\'s invitations.'];
    }

    /** @param class-string<\Throwable> $refusal */
    #[DataProvider('refusals')]
    public function testARefusedRevokeRemovesNothingAndTellsNobody(string $by, string $user, string $refusal, string $message): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->stand('other', invited: true, joined: true);

        $refused = $this->refusalOf($this->revoke($by, $user));

        self::assertSame($refusal, $refused::class);
        self::assertSame($message, $refused->getMessage());
        self::assertSame(self::USERS, $this->guests->invitedNames());
        self::assertSame(self::USERS, $this->liveNames());
        self::assertSame([], $this->guests->barSources());
        self::assertSame([], $this->dispatched);
    }

    public function testARevokeInAPartyThatDoesNotExistAnswersAsAnyMissingResource(): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->session = null;

        $refused = $this->refusalOf($this->revoke(by: 'host', user: 'guest'));

        // The shared not-found outcome, translated with the key a route's notFound() uses, so a
        // refused caller reads exactly as for a missing party in every request language.
        self::assertInstanceOf(NotFoundException::class, $refused);
        self::assertInstanceOf(TranslatableInterface::class, $refused);
        self::assertSame('errors.not_found.resource', $refused->trans(new IdentityTranslator()));
        self::assertSame(PartyNotFoundException::class, $refused::class);
        self::assertSame('Resource not found.', $refused->getMessage());
        self::assertSame(['host', 'guest'], $this->guests->invitedNames());
        self::assertSame(['host', 'guest'], $this->liveNames());
        self::assertSame([], $this->dispatched);
    }

    private function revoke(string $by, string $user, bool $unlessJoined = false): RevokePartyInvitationCommand
    {
        return new RevokePartyInvitationCommand($this->sessionId, $this->userIds[$by], $this->guests->publicIds[$user], $unlessJoined);
    }

    private function refusalOf(RevokePartyInvitationCommand $command): \Throwable
    {
        try {
            ($this->handler)($command);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $refused) {
            return $refused;
        }

        self::fail('The revoke was not refused.');
    }

    /** Stores whether the named user holds an invitation and a live participation. */
    private function stand(string $name, bool $invited, bool $joined): void
    {
        $id = $this->userIds[$name];
        if ($invited) {
            $this->guests->invite($name);
        }
        if ($joined) {
            $this->participants->put(PartyParticipant::join($id, $this->sessionId));
        }
    }

    private function leave(string $name, LeaveReason $reason): void
    {
        $participation = $this->stored($name) ?? self::fail('The user takes no part in the party.');
        $participation->leave($reason);
        $this->participants->put($participation);
    }

    private function stored(string $name): ?PartyParticipant
    {
        return $this->participants->stored($this->userIds[$name], $this->sessionId);
    }

    /** @return list<string> the names of the users who take part live, in the order of USERS */
    private function liveNames(): array
    {
        return array_values(array_filter(
            self::USERS,
            fn (string $name): bool => $this->stored($name)?->isLive() === true,
        ));
    }
}

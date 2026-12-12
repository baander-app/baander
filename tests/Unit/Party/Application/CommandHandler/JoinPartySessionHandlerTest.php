<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\CommandHandler;

use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\CommandHandler\JoinPartySessionHandler;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\PartyParticipantState;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\BarSource;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\PartyMemberService;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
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
 * A join is decided in one transaction that locks the joining user's row and then the party: a
 * live participation or an invitation admits, and anyone else is refused with the reason. The
 * ports here keep in memory which users hold an invitation or a bar, the participations, live or
 * ended, and the parties elsewhere that each user takes live part in: a read hands out a copy, so
 * only what the handler saves is stored. The party has room for three, and its host is invited
 * and takes part. The server's party settings are the production definitions over in-memory
 * stores.
 */
final class JoinPartySessionHandlerTest extends TestCase
{
    private const array USERS = ['host', 'guest', 'other'];

    private ?SyncedPartySession $session = null;
    private PartyGuests $guests;
    /** @var array<string, true> the users who take live part in another party, by user ID */
    private array $elsewhere = [];
    private InMemoryPartyParticipants $participants;
    /** @var array<string, Uuid> */
    private array $userIds = [];
    private Uuid $sessionId;
    private bool $inTransaction = false;
    private bool $locked = false;
    /** @var list<object> */
    private array $dispatched = [];
    private PartySettings $settings;
    private PartyTurns $turns;
    private JoinPartySessionHandler $handler;

    protected function setUp(): void
    {
        $this->turns = new PartyTurns(new DateTimeImmutable());
        foreach (self::USERS as $name) {
            $this->userIds[$name] = Uuid::v4();
        }
        $this->session = SyncedPartySession::create($this->userIds['host'], PartyKind::WatchParty, maxMembers: 3);
        $this->sessionId = $this->session->getId();
        $this->guests = new PartyGuests([], $this->sessionId, function (): void {
            self::assertTrue($this->locked, 'Invitations and bars are read under the party\'s lock.');
        });
        $this->guests->userIds = $this->userIds;
        $this->participants = new InMemoryPartyParticipants(function (): void {
            self::assertTrue($this->locked, 'Participation is decided under the party\'s lock.');
        });
        $this->stand('host', invited: true, joined: true);

        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('lockByUuid')->willReturnCallback(function (Uuid $id): ?SyncedPartySession {
            self::assertTrue($this->inTransaction, 'The party is locked inside the transaction.');
            $this->locked = true;
            $this->guests->locks[] = ['party', ''];

            return $this->session?->getId()->equals($id) === true
                ? SyncedPartySession::reconstitute(clone $this->session->getState())
                : null;
        });

        $sessions->method('findActiveSessionsForMember')->willReturnCallback(function (Uuid $userId): array {
            self::assertTrue($this->locked, 'A party elsewhere is looked for under the lock of the user\'s row.');

            return isset($this->elsewhere[$userId->toString()]) ? [SyncedPartySession::create(Uuid::v4(), PartyKind::Jam)] : [];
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
            self::assertFalse($this->inTransaction, 'The room hears of the new member after the commit.');
            $this->dispatched[] = $event;

            return $event;
        });

        $this->settings = new PartySettings();
        $members = new PartyMemberService($this->participants);
        $this->handler = new JoinPartySessionHandler(
            $this->turns->timelines($sessions, $members, $transaction, $events, $this->settings->hosting()),
            $members,
            $this->guests->invitations(),
            $events,
            $this->settings->limits(),
            $sessions,
            $this->guests->userLocks(),
            $this->guests->guestList($events),
        );
    }

    public function testAnInvitedUserBecomesAMemberAndTheRoomHearsOfItAfterTheCommit(): void
    {
        $this->stand('guest', invited: true);

        $membership = ($this->handler)($this->join('guest'));

        $participant = $membership->participant;
        self::assertTrue($participant->getUserId()->equals($this->userIds['guest']));
        self::assertTrue($participant->getSessionId()->equals($this->sessionId));
        self::assertTrue($participant->isLive());
        self::assertSame(MemberRole::Member, $membership->role);
        self::assertSame(['host', 'guest'], $this->liveNames());
        self::assertTrue($this->stored('guest')?->getId()->equals($participant->getId()));

        self::assertSame([PartyTimelineChanged::class, MemberJoined::class], array_map(get_class(...), $this->dispatched), 'The room hears the members changed and who joined.');
        self::assertSame([['join', 'guest'], ['party', '']], $this->guests->locks, 'The user\'s row is locked before the party\'s.');
        $joined = $this->dispatched[1];
        self::assertInstanceOf(MemberJoined::class, $joined);
        self::assertTrue($joined->getSessionId()->equals($this->sessionId));
        self::assertTrue($joined->getUserId()->equals($this->userIds['guest']));
        self::assertSame(MemberRole::Member->value, $joined->getRole());
    }

    public function testAnInvitedUserTakesTheLastPlaceInTheParty(): void
    {
        $this->stand('other', invited: true, joined: true);
        $this->stand('guest', invited: true);

        ($this->handler)($this->join('guest'));

        self::assertSame(self::USERS, $this->liveNames());
        self::assertCount(1, $this->announcedJoins());
    }

    public function testAParticipationThatEndedHoldsNoPlaceInTheParty(): void
    {
        $this->stand('other', invited: true, joined: true);
        // A third user took part and left: only the host and the other member hold a place.
        $this->participants->put($this->participation(Uuid::v4(), joinedAgo: '-2 hours', left: LeaveReason::Left));
        $this->stand('guest', invited: true);

        ($this->handler)($this->join('guest'));

        self::assertSame(self::USERS, $this->liveNames());
    }

    public function testAnInvitedUserWhoLeftResumesTheirOwnParticipationAndIsAnnouncedAgain(): void
    {
        $this->stand('guest', invited: true, left: LeaveReason::Left);
        $earlier = $this->stored('guest');

        $membership = ($this->handler)($this->join('guest'));

        $resumed = $this->stored('guest');
        self::assertNotNull($earlier);
        self::assertNotNull($resumed);
        self::assertTrue($resumed->getId()->equals($earlier->getId()), 'The participation is resumed, not replaced.');
        self::assertTrue($membership->participant->getId()->equals($earlier->getId()));
        self::assertTrue($resumed->isLive());
        self::assertNull($resumed->getLeaveReason());
        self::assertGreaterThan($earlier->getJoinedAt(), $resumed->getJoinedAt(), 'The resumed participation joined now.');
        self::assertCount(2, $this->participants->inSession($this->sessionId), 'A user holds one participation in a party.');
        self::assertCount(1, $this->announcedJoins());
    }

    /** @return iterable<string, array{bool, bool}> whether the member still holds an invitation and whether the party is full */
    public static function returningMembers(): iterable
    {
        yield 'a member who is invited' => [true, false];
        // The live participation alone admits: it is what the join wrote.
        yield 'a member who holds no invitation' => [false, false];
        // A returning member already holds a place.
        yield 'a member of a full party' => [true, true];
        yield 'a member of a full party who holds no invitation' => [false, true];
    }

    #[DataProvider('returningMembers')]
    public function testAMemberJoiningAgainKeepsTheirParticipationUnchangedAndIsNotAnnouncedAgain(bool $invited, bool $full): void
    {
        $this->stand('guest', $invited, joined: true);
        if ($full) {
            $this->stand('other', invited: true, joined: true);
        }
        $before = $this->stored('guest');

        $membership = ($this->handler)($this->join('guest'));

        self::assertNotNull($before);
        self::assertTrue($membership->participant->getId()->equals($before->getId()));
        self::assertSame(MemberRole::Member, $membership->role);
        self::assertEquals($before->getState(), $this->stored('guest')?->getState(), 'The stored participation is unchanged.');
        self::assertSame([], $this->dispatched);
    }

    public function testAJoinFromAPlayerMakesItTheMembersFollowingDeviceWithALeaseFromThePartyClock(): void
    {
        $this->stand('guest', invited: true);

        ($this->handler)($this->join('guest', device: 'living-room-tv'));

        $guest = $this->stored('guest');
        self::assertSame('living-room-tv', $guest?->getFollowDevice());
        self::assertSame(MemberState::Following, $guest->getMemberState());
        self::assertEquals($this->turns->now->modify('+60 seconds'), $guest->getLeaseExpiresAt());
    }

    public function testAMemberJoiningAgainFromAnotherPlayerFollowsOnIt(): void
    {
        $this->stand('guest', invited: true, joined: true);

        ($this->handler)($this->join('guest', device: 'phone'));

        self::assertSame('phone', $this->stored('guest')?->getFollowDevice());
        self::assertTrue($this->stored('guest')->isLive());
        self::assertSame([], $this->announcedJoins(), 'A returning member is not announced again.');
    }

    public function testAPartyNobodyFollowedForTenMinutesHasEndedWhenSomeoneJoins(): void
    {
        $this->stand('guest', invited: true);
        // The host's player last reported 61 s before the lease ran out, ten minutes ago.
        $this->turns->advance(50.0 + 600.0);

        $this->assertRefusedWith(PartyRefusal::Ended, 'party_ended', $this->refusalOf($this->join('guest')));
        self::assertSame([], $this->announcedJoins());
    }

    public function testTheHostsMembershipCarriesTheHostRole(): void
    {
        $membership = ($this->handler)($this->join('host'));

        self::assertSame(MemberRole::Host, $membership->role);
        self::assertTrue($membership->participant->getUserId()->equals($this->userIds['host']));
    }

    public function testAJoinToAPartyThatDoesNotExistAnswersAsAnyMissingResource(): void
    {
        $this->stand('guest', invited: true);
        $this->session = null;
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        // The shared not-found outcome, translated with the key a route's notFound() uses, so a
        // refused caller reads exactly as for a missing party in every request language.
        self::assertInstanceOf(NotFoundException::class, $refused);
        self::assertInstanceOf(TranslatableInterface::class, $refused);
        self::assertSame('errors.not_found.resource', $refused->trans(new IdentityTranslator()));
        self::assertSame(PartyNotFoundException::class, $refused::class);
        self::assertSame('Resource not found.', $refused->getMessage());
        self::assertEquals($before, $this->states());
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{bool, bool, ?LeaveReason, PartyRefusal}> whether the party has ended, whether it is full, how the user's earlier participation ended, and the refusal */
    public static function uninvitedUsers(): iterable
    {
        yield 'an active party' => [false, false, null, PartyRefusal::NotInvited];
        yield 'a full party' => [false, true, null, PartyRefusal::NotInvited];
        yield 'an ended party' => [true, false, null, PartyRefusal::Ended];
        yield 'an ended and full party' => [true, true, null, PartyRefusal::Ended];
        // An ended participation admits nobody: only a live one or an invitation does.
        yield 'an active party the user left' => [false, false, LeaveReason::Left, PartyRefusal::NotInvited];
        yield 'an active party the user left by losing access' => [false, false, LeaveReason::AccessEnded, PartyRefusal::NotInvited];
    }

    #[DataProvider('uninvitedUsers')]
    public function testAUserWithNeitherALiveParticipationNorAnInvitationIsToldWhy(bool $ended, bool $full, ?LeaveReason $left, PartyRefusal $refusal): void
    {
        $this->stand('other', invited: true, joined: $full);
        if ($full) {
            // The host, the other member and one more user fill the three places.
            $this->participants->put(PartyParticipant::join(Uuid::v4(), $this->sessionId));
        }
        if ($left !== null) {
            $this->stand('guest', invited: false, left: $left);
        }
        if ($ended) {
            $this->session?->endSession();
        }
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        $this->assertRefusedWith($refusal, $refusal->value, $refused);
        self::assertEquals($before, $this->states());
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
    public function testABarKeepsTheUserOutAndSaysWhoBarredThem(BarSource $source, PartyRefusal $refusal): void
    {
        $this->stand('guest', invited: false, left: LeaveReason::Removed);
        $this->guests->bar('guest', $source);
        $before = $this->states();

        $this->assertRefusedWith($refusal, $refusal->value, $this->refusalOf($this->join('guest')));
        self::assertEquals($before, $this->states());
        self::assertSame([], $this->dispatched);
    }

    public function testAnInvitedUserLiveInAnotherPartyIsToldToLeaveItFirst(): void
    {
        $this->stand('guest', invited: true);
        $this->elsewhere[$this->userIds['guest']->toString()] = true;
        $before = $this->states();

        $this->assertRefusedWith(PartyRefusal::InAnotherParty, 'party_in_another_party', $this->refusalOf($this->join('guest')));
        self::assertEquals($before, $this->states());

        unset($this->elsewhere[$this->userIds['guest']->toString()]);
        ($this->handler)($this->join('guest'));
        self::assertSame(['host', 'guest'], $this->liveNames(), 'Once they left the other party, they join.');
    }

    public function testAFullPartyIsReportedBeforeAPartyElsewhere(): void
    {
        $this->stand('other', invited: true, joined: true);
        $this->participants->put(PartyParticipant::join(Uuid::v4(), $this->sessionId));
        $this->stand('guest', invited: true);
        $this->elsewhere[$this->userIds['guest']->toString()] = true;

        $this->assertRefusedWith(PartyRefusal::Full, 'party_full', $this->refusalOf($this->join('guest')));
    }

    public function testAMemberJoiningAgainIsNotAskedAboutOtherParties(): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->elsewhere[$this->userIds['guest']->toString()] = true;

        $membership = ($this->handler)($this->join('guest'));

        self::assertTrue($membership->participant->isLive());
    }

    /** @return iterable<string, array{string}> */
    public static function departedAccounts(): iterable
    {
        yield 'a disabled account' => ['disabled'];
        yield 'a deleted account' => ['gone'];
    }

    #[DataProvider('departedAccounts')]
    public function testAnAccountDisabledOrDeletedBeforeTheLockIsRefusedBeforeThePartyIsLocked(string $state): void
    {
        $this->stand('guest', invited: true);
        $this->guests->{$state}[$this->userIds['guest']->toString()] = true;
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        self::assertSame(AccessDeniedException::class, $refused::class);
        self::assertSame([['join', 'guest']], $this->guests->locks);
        self::assertEquals($before, $this->states());
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{string, bool, bool, PartyRefusal, string}> the user's standing, whether the party has ended, whether it is full, and the refusal with its code */
    public static function partiesThatRefuseAnAdmittedUser(): iterable
    {
        yield 'a member returning to an ended party' => ['member', true, false, PartyRefusal::Ended, 'party_ended'];
        yield 'an invited user joining an ended party' => ['invitee', true, false, PartyRefusal::Ended, 'party_ended'];
        yield 'an invited user joining a full party' => ['invitee', false, true, PartyRefusal::Full, 'party_full'];
        yield 'an invited user joining an ended and full party' => ['invitee', true, true, PartyRefusal::Ended, 'party_ended'];
        yield 'an invited user who left joining a full party' => ['former', false, true, PartyRefusal::Full, 'party_full'];
    }

    #[DataProvider('partiesThatRefuseAnAdmittedUser')]
    public function testAnEndedPartyRefusesItsMembersAndInviteesAndAFullOneItsInvitees(string $standing, bool $ended, bool $full, PartyRefusal $refusal, string $code): void
    {
        $this->stand('guest', invited: true, joined: $standing === 'member', left: $standing === 'former' ? LeaveReason::Left : null);
        $this->stand('other', invited: true, joined: true);
        if ($full) {
            $this->participants->put(PartyParticipant::join(Uuid::v4(), $this->sessionId));
        }
        if ($ended) {
            $this->session?->endSession();
        }
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        $this->assertRefusedWith($refusal, $code, $refused);
        self::assertEquals($before, $this->states(), 'A refused join changes no participation.');
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{bool}> whether the member still holds an invitation */
    public static function membersOfAnEndedParty(): iterable
    {
        yield 'a member who is invited' => [true];
        // Membership alone decides: a member is told the party ended, invited or not.
        yield 'a member who holds no invitation' => [false];
    }

    #[DataProvider('membersOfAnEndedParty')]
    public function testAMemberWhoseParticipationEndedWithThePartyIsToldItHasEndedAndNothingChanges(bool $invited): void
    {
        $this->stand('guest', $invited, left: LeaveReason::PartyEnded);
        $this->session?->endSession();
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        $this->assertRefusedWith(PartyRefusal::Ended, 'party_ended', $refused);
        self::assertEquals($before, $this->states(), 'The ended participation is not resumed.');
        self::assertSame([], $this->dispatched);
    }

    /** @return iterable<string, array{string}> the standing of a user who would join the party anew */
    public static function newJoiners(): iterable
    {
        yield 'an invited user' => ['invitee'];
        yield 'an invited user who left' => ['former'];
    }

    #[DataProvider('newJoiners')]
    public function testWhilePartiesAreSwitchedOffANewJoinIsRefusedAndNothingChanges(string $standing): void
    {
        $this->stand('guest', invited: true, left: $standing === 'former' ? LeaveReason::Left : null);
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        $this->assertRefusedWith(PartyRefusal::SwitchedOff, 'parties_switched_off', $refused);
        self::assertEquals($before, $this->states());
        self::assertSame([], $this->dispatched);
    }

    public function testWhilePartiesAreSwitchedOffAMemberKeepsTheirPlaceInTheRunningParty(): void
    {
        $this->stand('guest', invited: true, joined: true);
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);
        $before = $this->stored('guest');

        $membership = ($this->handler)($this->join('guest'));

        self::assertNotNull($before);
        self::assertTrue($membership->participant->getId()->equals($before->getId()));
        self::assertTrue($this->stored('guest')?->isLive());
        self::assertSame([], $this->dispatched);
    }

    public function testAMissingInvitationIsReportedBeforeSwitchedOffParties(): void
    {
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);

        $this->assertRefusedWith(PartyRefusal::NotInvited, 'party_not_invited', $this->refusalOf($this->join('guest')));
    }

    public function testAnEndedPartyIsReportedBeforeSwitchedOffParties(): void
    {
        $this->stand('guest', invited: true);
        $this->session?->endSession();
        $this->settings->setSystem(PartySettingDefinitions::ENABLED, false);

        $this->assertRefusedWith(PartyRefusal::Ended, 'party_ended', $this->refusalOf($this->join('guest')));
    }

    public function testALoweredServerLimitRefusesTheNextJoinAndRemovesNobody(): void
    {
        // The party was created for three; the host and one member take part.
        $this->stand('other', invited: true, joined: true);
        $this->stand('guest', invited: true);
        $this->settings->setSystem(PartySettingDefinitions::MAX_MEMBERS, 2);
        $before = $this->states();

        $refused = $this->refusalOf($this->join('guest'));

        $this->assertRefusedWith(PartyRefusal::Full, 'party_full', $refused);
        self::assertEquals($before, $this->states(), 'Nobody leaves the party.');
        self::assertSame(['host', 'other'], $this->liveNames());
        self::assertSame([], $this->dispatched);
    }

    public function testALimitLoweredBelowThePartysSizeKeepsEveryMemberAndAdmitsAReturningOne(): void
    {
        $this->stand('other', invited: true, joined: true);
        $this->stand('guest', invited: true, joined: true);
        $this->settings->setSystem(PartySettingDefinitions::MAX_MEMBERS, 2);

        $membership = ($this->handler)($this->join('guest'));

        self::assertTrue($membership->participant->isLive());
        self::assertSame(self::USERS, $this->liveNames());
    }

    public function testTheSmallerOfThePartysSizeAndTheServerLimitApplies(): void
    {
        // The server allows more than the three the party was created for.
        $this->stand('other', invited: true, joined: true);
        $this->participants->put(PartyParticipant::join(Uuid::v4(), $this->sessionId));
        $this->stand('guest', invited: true);
        $this->settings->setSystem(PartySettingDefinitions::MAX_MEMBERS, 10);

        $this->assertRefusedWith(PartyRefusal::Full, 'party_full', $this->refusalOf($this->join('guest')));
    }

    private function assertRefusedWith(PartyRefusal $refusal, string $code, \Throwable $refused): void
    {
        self::assertInstanceOf(PartyRefusedException::class, $refused);
        self::assertSame($refusal, $refused->refusal);
        self::assertSame(['reason' => $code], $refused->details);
    }

    private function join(string $user, ?string $device = null): JoinPartySessionCommand
    {
        return new JoinPartySessionCommand($this->userIds[$user], $this->sessionId, $device);
    }

    private function refusalOf(JoinPartySessionCommand $command): \Throwable
    {
        try {
            $membership = ($this->handler)($command);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (\Throwable $refused) {
            return $refused;
        }

        self::fail('The join was not refused; it answered ' . $membership::class . '.');
    }

    /**
     * Stores whether the named user holds an invitation, and a live participation or one that
     * ended for the given reason.
     */
    private function stand(string $name, bool $invited, bool $joined = false, ?LeaveReason $left = null): void
    {
        $id = $this->userIds[$name];
        if ($invited) {
            $this->guests->invite($name);
        }
        if ($joined || $left !== null) {
            $this->participants->put($this->participation($id, joinedAgo: '-1 hour', left: $left));
        }
    }

    private function participation(Uuid $userId, string $joinedAgo, ?LeaveReason $left): PartyParticipant
    {
        $joinedAt = new DateTimeImmutable($joinedAgo);

        return PartyParticipant::reconstitute(new PartyParticipantState(
            id: Uuid::v4(),
            publicId: new PublicId(),
            userId: $userId,
            sessionId: $this->sessionId,
            joinedAt: $joinedAt,
            leftAt: $left === null ? null : $joinedAt->modify('+10 minutes'),
            leaveReason: $left,
            // A live member's player reported moments ago.
            leaseExpiresAt: $left === null ? $this->turns->now->modify('+50 seconds') : null,
            updatedAt: $joinedAt,
        ));
    }

    /** @return list<MemberJoined> */
    private function announcedJoins(): array
    {
        return array_values(array_filter($this->dispatched, static fn (object $event): bool => $event instanceof MemberJoined));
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

    /** @return list<PartyParticipantState> every stored participation's state */
    private function states(): array
    {
        return array_map(
            static fn (PartyParticipant $participation): PartyParticipantState => $participation->getState(),
            $this->participants->inSession($this->sessionId),
        );
    }
}

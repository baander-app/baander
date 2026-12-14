<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Infrastructure\EventListener;

use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartyJoinRequestSettled;
use App\Party\Domain\Event\PartyJoinRequested;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Party\Infrastructure\EventListener\LivePartyRoomListener;
use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Infrastructure\RecordingLivePartyRooms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class LivePartyRoomListenerTest extends TestCase
{
    public function testAMemberWhoLeftIsToldSoOnEveryDeviceBeforeTheirSocketsLeaveTheRoom(): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create($userId, PartyKind::WatchParty);
        $userPublicId = new PublicId();
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session, $userPublicId, [self::left($userId, $session, LeaveReason::Left)])
            ->dispatch(new MemberLeft($session->getId(), $userId));

        self::assertSame([
            ['notify', $userId->toString(), $session->getPublicId()->toString(), 'left'],
            ['removeMember', $session->getId()->toString(), $userId->toString(), $session->getPublicId()->toString(), $userPublicId->toString(), 'left'],
        ], $rooms->calls);
    }

    public function testAMemberWhoseAccountWasDeletedIsTakenOutOfTheRoomAndToldNothing(): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::WatchParty);
        $userPublicId = new PublicId();
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session, $userPublicId, [self::left($userId, $session, LeaveReason::AccountDeleted)])
            ->dispatch(new MemberLeft($session->getId(), $userId));

        self::assertSame([
            ['removeMember', $session->getId()->toString(), $userId->toString(), $session->getPublicId()->toString(), $userPublicId->toString(), 'account_deleted'],
        ], $rooms->calls);
    }

    public function testAUserWhoJoinsOrStartsAPartyIsToldSoOnTheirSocketsOutsideItsRoom(): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::Jam);
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session)->dispatch(new MemberJoined($session->getId(), $userId, 'member'));

        self::assertSame([
            ['notifyOutsideRoom', $session->getId()->toString(), $userId->toString(), $session->getPublicId()->toString(), 'joined'],
        ], $rooms->calls);
    }

    public function testAJoinNoticeThatCannotBeSentIsLoggedAndTheJoinStands(): void
    {
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::Jam);
        $rooms = $this->createStub(LivePartyRoomsPortInterface::class);
        $rooms->method('notifyOutsideRoom')->willThrowException(new \RuntimeException('The socket server is away.'));
        $logger = new ListenerRecordingLogger();

        $this->dispatcher($rooms, $session, logger: $logger)
            ->dispatch(new MemberJoined($session->getId(), Uuid::generate(), 'member'));

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0][0]);
        self::assertSame('joined', $logger->records[0][2]['notice']);
    }

    public function testARemovedMemberIsToldSoBeforeTheirSocketsLeaveTheRoom(): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::WatchParty);
        $userPublicId = new PublicId();
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session, $userPublicId, [self::left($userId, $session, LeaveReason::Removed)])
            ->dispatch(new MemberLeft($session->getId(), $userId));

        self::assertSame([
            ['notify', $userId->toString(), $session->getPublicId()->toString(), 'removed'],
            ['removeMember', $session->getId()->toString(), $userId->toString(), $session->getPublicId()->toString(), $userPublicId->toString(), 'removed'],
        ], $rooms->calls);
    }

    public function testAnEndedPartyTellsEachMemberItEndedBeforeItEmptiesItsRoom(): void
    {
        $host = Uuid::generate();
        $guest = Uuid::generate();
        $session = SyncedPartySession::create($host, PartyKind::Jam);
        $rooms = new RecordingLivePartyRooms();
        $members = [self::left($host, $session, LeaveReason::PartyEnded), self::left($guest, $session, LeaveReason::PartyEnded)];

        $this->dispatcher($rooms, $session, members: $members)->dispatch(new PartySessionEnded($session->getId(), $host));

        self::assertSame([
            ['notify', $host->toString(), $session->getPublicId()->toString(), 'party_ended'],
            ['notify', $guest->toString(), $session->getPublicId()->toString(), 'party_ended'],
            ['close', $session->getId()->toString()],
        ], $rooms->calls);
    }

    public function testAMemberAnAdministratorRemovedIsToldSoAndTheRoomHearsTheSameReason(): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::WatchParty);
        $userPublicId = new PublicId();
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session, $userPublicId, [self::left($userId, $session, LeaveReason::RemovedByAdministrator)])
            ->dispatch(new MemberLeft($session->getId(), $userId));

        self::assertSame([
            ['notify', $userId->toString(), $session->getPublicId()->toString(), 'removed_by_administrator'],
            ['removeMember', $session->getId()->toString(), $userId->toString(), $session->getPublicId()->toString(), $userPublicId->toString(), 'removed_by_administrator'],
        ], $rooms->calls);
    }

    public function testAPartyAnAdministratorEndedTellsEachMemberAnAdministratorEndedIt(): void
    {
        $host = Uuid::generate();
        $guest = Uuid::generate();
        $session = SyncedPartySession::create($host, PartyKind::WatchParty);
        $session->endSession(new \DateTimeImmutable('2026-12-13T03:00:00+00:00'), byAdministrator: true);
        $rooms = new RecordingLivePartyRooms();
        $members = [self::left($host, $session, LeaveReason::PartyEnded), self::left($guest, $session, LeaveReason::PartyEnded)];

        $this->dispatcher($rooms, $session, members: $members)->dispatch(new PartySessionEnded($session->getId(), $host));

        self::assertSame([
            ['notify', $host->toString(), $session->getPublicId()->toString(), 'party_ended_by_administrator'],
            ['notify', $guest->toString(), $session->getPublicId()->toString(), 'party_ended_by_administrator'],
            ['close', $session->getId()->toString()],
        ], $rooms->calls);
    }

    public function testAnEndedPartyWhoseMembersCannotBeReadIsLoggedAndItsRoomKeptForTheReconciler(): void
    {
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::WatchParty);
        $rooms = new RecordingLivePartyRooms();
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByUuid')->willReturn($session);
        $failure = new \RuntimeException('the database went away');
        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('findMembersBySession')->willThrowException($failure);
        $logger = new ListenerRecordingLogger();
        $listener = new LivePartyRoomListener(
            $rooms,
            $sessions,
            $this->createStub(PartyPublicIdentityPortInterface::class),
            $members,
            $this->createStub(PartySocketInterface::class),
            $logger,
        );

        $listener->onSessionEnded(new PartySessionEnded($session->getId(), Uuid::generate()));

        self::assertSame([], $rooms->calls, 'The room keeps its sockets, so the reconciler finds them and tells them the party ended.');
        self::assertSame(['error'], array_column($logger->records, 0));
        self::assertSame($session->getId()->toString(), $logger->records[0][2]['session_id']);
        self::assertSame($failure, $logger->records[0][2]['exception']);
    }

    public function testEachChangeOfThePartyTimelineSendsTheRoomThePartysStateAsItsMembersReadIt(): void
    {
        $sessionId = Uuid::generate();
        $member = Uuid::generate();
        $state = static fn (Uuid $recipient): array => ['type' => 'party.state', 'sessionId' => 'party-public-id', 'party' => ['revision' => 4, 'readBy' => $recipient->toString()]];
        $parties = $this->createMock(PartySocketInterface::class);
        $parties->expects(self::once())->method('state')->with($sessionId)->willReturn($state);
        $rooms = new RecordingLivePartyRooms(recipient: $member);

        $this->dispatcher($rooms, parties: $parties)->dispatch(self::changed($sessionId));

        self::assertSame([['broadcastState', $sessionId->toString(), $state($member)]], $rooms->calls);
    }

    public function testAStateThatCannotBeReadIsLoggedAndTheChangeStands(): void
    {
        $sessionId = Uuid::generate();
        $parties = $this->createStub(PartySocketInterface::class);
        $parties->method('state')->willThrowException(new \RuntimeException('the database went away'));
        $logger = new ListenerRecordingLogger();
        $listener = new LivePartyRoomListener(
            new RecordingLivePartyRooms(),
            $this->createStub(PartySessionPortInterface::class),
            $this->createStub(PartyPublicIdentityPortInterface::class),
            $this->createStub(PartyMemberPortInterface::class),
            $parties,
            $logger,
        );

        $listener->onTimelineChanged(self::changed($sessionId));

        self::assertSame(['error'], array_column($logger->records, 0));
        self::assertSame($sessionId->toString(), $logger->records[0][2]['session_id']);
        self::assertInstanceOf(\RuntimeException::class, $logger->records[0][2]['exception']);
    }

    public function testALeaveFromAPartyThatIsGoneEmptiesItsRoom(): void
    {
        $sessionId = Uuid::generate();
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms)->dispatch(new MemberLeft($sessionId, Uuid::generate()));

        self::assertSame([['close', $sessionId->toString()]], $rooms->calls);
    }

    /** @return iterable<string, array{string}> the read of the departed user that fails */
    public static function departedUserReads(): iterable
    {
        yield 'their public ID' => ['public ID'];
        yield 'their participation' => ['participation'];
    }

    #[DataProvider('departedUserReads')]
    public function testALeaveWhoseUserCannotBeReadIsLoggedAndTheRoomKeepsItsSocketsForTheReconciler(string $read): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::WatchParty);
        $rooms = new RecordingLivePartyRooms();
        $failure = new \RuntimeException('the database went away');
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByUuid')->willReturn($session);
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $members = $this->createStub(PartyMemberPortInterface::class);
        if ($read === 'public ID') {
            $identities->method('userPublicId')->willThrowException($failure);
        } else {
            $identities->method('userPublicId')->willReturn(new PublicId());
            $members->method('findByUserAndSession')->willThrowException($failure);
        }
        $logger = new ListenerRecordingLogger();
        $listener = new LivePartyRoomListener(
            $rooms,
            $sessions,
            $identities,
            $members,
            $this->createStub(PartySocketInterface::class),
            $logger,
        );

        $listener->onMemberLeft(new MemberLeft($session->getId(), $userId));

        self::assertSame([], $rooms->calls, 'The room keeps every socket, the departed user\'s too, for the reconciler to take out.');
        self::assertSame(['error'], array_column($logger->records, 0));
        self::assertSame($session->getId()->toString(), $logger->records[0][2]['session_id']);
        self::assertSame($userId->toString(), $logger->records[0][2]['user_id']);
        self::assertSame($failure, $logger->records[0][2]['exception']);
    }

    public function testALeaveTheRoomCannotCarryOutIsLoggedAndTheLeaveStands(): void
    {
        $userId = Uuid::generate();
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::WatchParty);
        $rooms = $this->createStub(LivePartyRoomsPortInterface::class);
        $rooms->method('removeMember')->willThrowException(new \RuntimeException('The socket server is away.'));
        $logger = new ListenerRecordingLogger();

        $this->dispatcher($rooms, $session, members: [self::left($userId, $session, LeaveReason::Left)], logger: $logger)
            ->dispatch(new MemberLeft($session->getId(), $userId));

        self::assertSame(['error'], array_column($logger->records, 0));
        self::assertSame($userId->toString(), $logger->records[0][2]['user_id']);
    }

    /** The user's participation in the party, ended for the reason. */
    private static function left(Uuid $userId, SyncedPartySession $session, LeaveReason $reason): PartyParticipant
    {
        $participant = PartyParticipant::join($userId, $session->getId());
        $participant->leave($reason);

        return $participant;
    }

    private static function changed(Uuid $sessionId): PartyTimelineChanged
    {
        return new PartyTimelineChanged(
            sessionId: $sessionId,
            sessionPublicId: new PublicId(),
            revision: 4,
            playbackState: PlaybackState::Paused,
            position: 42.5,
            anchorPosition: 40.0,
            observedAt: new \DateTimeImmutable('2026-11-17T09:00:00.125000+00:00'),
        );
    }

    public function testARequestToJoinTellsTheHost(): void
    {
        $host = Uuid::generate();
        $requester = Uuid::generate();
        $session = SyncedPartySession::create($host, PartyKind::Jam);
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session)->dispatch(new PartyJoinRequested($session->getId(), $requester));

        self::assertSame([['notify', $host->toString(), $session->getPublicId()->toString(), 'join_request']], $rooms->calls);
    }

    /** @return iterable<string, array{JoinRequestOutcome, bool, string}> the outcome, whether the requester hears of it rather than the host, and the notice */
    public static function settledRequests(): iterable
    {
        yield 'a cancelled request tells the host' => [JoinRequestOutcome::Cancelled, false, 'join_request_cancelled'];
        yield 'an admitted request tells the requester' => [JoinRequestOutcome::Admitted, true, 'admitted'];
        yield 'a declined request tells the requester' => [JoinRequestOutcome::Declined, true, 'declined'];
    }

    #[DataProvider('settledRequests')]
    public function testASettledRequestTellsWhoeverDidNotSettleIt(JoinRequestOutcome $outcome, bool $toRequester, string $notice): void
    {
        $host = Uuid::generate();
        $requester = Uuid::generate();
        $session = SyncedPartySession::create($host, PartyKind::Jam);
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms, $session)->dispatch(new PartyJoinRequestSettled($session->getId(), $requester, $outcome));

        $recipient = $toRequester ? $requester : $host;
        self::assertSame([['notify', $recipient->toString(), $session->getPublicId()->toString(), $notice]], $rooms->calls);
    }

    public function testANoticeForAPartyThatIsGoneIsDropped(): void
    {
        $rooms = new RecordingLivePartyRooms();

        $this->dispatcher($rooms)->dispatch(new PartyJoinRequested(Uuid::generate(), Uuid::generate()));

        self::assertSame([], $rooms->calls);
    }

    public function testANoticeThatCannotBeSentIsLoggedAndTheRequestStands(): void
    {
        $session = SyncedPartySession::create(Uuid::generate(), PartyKind::Jam);
        $rooms = $this->createStub(LivePartyRoomsPortInterface::class);
        $rooms->method('notify')->willThrowException(new \RuntimeException('The socket server is away.'));
        $logger = new ListenerRecordingLogger();

        $this->dispatcher($rooms, $session, logger: $logger)
            ->dispatch(new PartyJoinRequestSettled($session->getId(), Uuid::generate(), JoinRequestOutcome::Declined));

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0][0]);
        self::assertSame('declined', $logger->records[0][2]['notice']);
    }

    /** @param list<PartyParticipant> $members the participations the member port holds */
    private function dispatcher(
        LivePartyRoomsPortInterface $rooms,
        ?SyncedPartySession $session = null,
        ?PublicId $userPublicId = null,
        array $members = [],
        ?PartySocketInterface $parties = null,
        ?LoggerInterface $logger = null,
    ): EventDispatcher {
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findByUuid')->willReturn($session);
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $identities->method('userPublicId')->willReturn($userPublicId ?? new PublicId());
        $memberPort = $this->createStub(PartyMemberPortInterface::class);
        $memberPort->method('findByUserAndSession')->willReturnCallback(static function (Uuid $userId) use ($members): ?PartyParticipant {
            foreach ($members as $member) {
                if ($member->getUserId()->equals($userId)) {
                    return $member;
                }
            }

            return null;
        });
        $memberPort->method('findMembersBySession')->willReturn($members);
        $listener = new LivePartyRoomListener(
            $rooms,
            $sessions,
            $identities,
            $memberPort,
            $parties ?? $this->createStub(PartySocketInterface::class),
            $logger ?? new NullLogger(),
        );
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(MemberJoined::class, $listener->onMemberJoined(...));
        $dispatcher->addListener(MemberLeft::class, $listener->onMemberLeft(...));
        $dispatcher->addListener(PartySessionEnded::class, $listener->onSessionEnded(...));
        $dispatcher->addListener(PartyTimelineChanged::class, $listener->onTimelineChanged(...));
        $dispatcher->addListener(PartyJoinRequested::class, $listener->onJoinRequested(...));
        $dispatcher->addListener(PartyJoinRequestSettled::class, $listener->onJoinRequestSettled(...));

        return $dispatcher;
    }
}

final class ListenerRecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> */
    public array $records = [];

    /** @param mixed[] $context */
    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

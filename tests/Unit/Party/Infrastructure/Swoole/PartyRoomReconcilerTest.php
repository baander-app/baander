<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Infrastructure\Swoole;

use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\Swoole\PartyRoomReconciler;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Infrastructure\RecordingLivePartyRooms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Swoole\Event;
use Swoole\Coroutine;
use Swoole\Server;
use Swoole\Timer;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole as SwooleBridge;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePool;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * The party room reconciler of HTTP worker 0: its timer lifecycle, and the runs that bring
 * every party room up to date with the parties as stored, whichever process changed them.
 */
final class PartyRoomReconcilerTest extends TestCase
{
    private RecordingLivePartyRooms $rooms;
    private PartyRoomReconcilerRecordingLogger $logger;

    /** @var array<string, SyncedPartySession> the stored parties, by ID */
    private array $parties = [];

    /** @var array<string, int> by party ID: the revision the next settle brings a party whose deadline has passed to */
    private array $due = [];

    /** @var list<PartyParticipant> the stored participations */
    private array $participations = [];

    /** @var list<string> the parties a settle command was sent for, in order */
    private array $settled = [];

    /** @var array<string, \Throwable> by party ID: what reading the party's state throws */
    private array $unreadable = [];

    /** Called from inside the query for running parties, while a tick is running. */
    private ?\Closure $duringQuery = null;

    private int $runningQueries = 0;

    protected function setUp(): void
    {
        if (!\extension_loaded('swoole')) {
            self::markTestSkipped('The reconciler timer requires Swoole.');
        }
        $this->rooms = new RecordingLivePartyRooms();
        $this->logger = new PartyRoomReconcilerRecordingLogger();
    }

    protected function tearDown(): void
    {
        Timer::clearAll();
        // With no timer left this returns at once and frees the event loop; otherwise Swoole
        // runs the loop itself when the process ends, with a deprecation notice.
        Event::wait();
    }

    // --- Lifecycle ---

    public function testHttpWorkerZeroKeepsATimerUntilItStopsAndStartsItAgainOnTheNextStart(): void
    {
        $reconciler = $this->reconciler();
        $server = self::server();

        $reconciler->onWorkerStarted(new WorkerStartedEvent($server, 0));
        self::assertSame(1, Timer::stats()['num']);
        // The first run waits one interval; nothing has been read yet.
        self::assertSame(0, $this->runningQueries);

        $reconciler->onWorkerStopped(new WorkerStoppedEvent($server, 0));
        self::assertSame(0, Timer::stats()['num']);

        $reconciler->onWorkerStarted(new WorkerStartedEvent($server, 0));
        self::assertSame(1, Timer::stats()['num']);
    }

    public function testATaskWorkerStartsNoTimer(): void
    {
        $server = self::server();
        $server->taskworker = true;

        $this->reconciler()->onWorkerStarted(new WorkerStartedEvent($server, 0));

        self::assertSame(0, Timer::stats()['num']);
    }

    public function testHttpWorkerOneStartsNoTimer(): void
    {
        $this->reconciler()->onWorkerStarted(new WorkerStartedEvent(self::server(), 1));

        self::assertSame(0, Timer::stats()['num']);
    }

    public function testStopClearsTheTimerOnceAndOnWorkerStoppedAfterItDoesNothing(): void
    {
        $reconciler = $this->reconciler();
        $server = self::server();
        $reconciler->onWorkerStarted(new WorkerStartedEvent($server, 0));

        $reconciler->stop();
        $reconciler->stop();
        $reconciler->onWorkerStopped(new WorkerStoppedEvent($server, 0));

        self::assertSame(0, Timer::stats()['num']);
    }

    public function testWhileTheServerDrainsATickReadsAndSendsNothing(): void
    {
        $this->party(revision: 3);
        $this->due[array_key_first($this->parties)] = 4;
        $this->rooms->occupants = [array_key_first($this->parties) => [Uuid::generate()]];
        $drain = $this->createStub(ServerDrainStateInterface::class);
        $drain->method('isDraining')->willReturn(true);

        $this->reconciler(drain: $drain)->tick();

        self::assertSame(0, $this->runningQueries);
        self::assertSame([], $this->settled);
        self::assertSame([], $this->rooms->calls);
        self::assertSame([], $this->logger->records);
    }

    public function testATickThatStartsWhileThePreviousTickStillRunsSkipsAndWarns(): void
    {
        $this->party(revision: 3);
        $reconciler = $this->reconciler();
        $this->duringQuery = static function () use ($reconciler): void {
            $reconciler->tick();
        };

        $reconciler->tick();

        self::assertSame(1, $this->runningQueries);
        self::assertSame(['warning'], array_column($this->logger->records, 0));
        self::assertStringContainsString('previous tick', $this->logger->records[0][1]);

        // Once the running tick has finished, the next one runs again.
        $reconciler->tick();
        self::assertSame(2, $this->runningQueries);
        self::assertCount(1, $this->logger->records);
    }

    public function testEachTickGivesBackThePooledServicesItsCoroutineTook(): void
    {
        $pool = new PartyRoomReconcilerRecordingPool();
        $reconciler = $this->reconciler(coWrapper: new CoWrapper(new ServicePoolContainer([0 => [$pool]]), new SwooleBridge()));
        $ticks = [];

        \Swoole\Coroutine\run(static function () use ($reconciler, &$ticks): void {
            $ticks[] = Coroutine::getCid();
            $reconciler->tick();
        });

        self::assertSame($ticks, $pool->released);
    }

    // --- Revisions ---

    public function testTheFirstTickSendsEveryRunningPartyToItsRoomOnceAndALaterTickOnlyANewerRevision(): void
    {
        $first = $this->party(revision: 3);
        $second = $this->party(revision: 5);
        $this->party(revision: 9, ended: true);
        $reconciler = $this->reconciler();

        $reconciler->tick();

        self::assertEqualsCanonicalizing([
            ['broadcastState', $first, $this->state($first, 3)],
            ['broadcastState', $second, $this->state($second, 5)],
        ], $this->rooms->calls);

        $this->rooms->calls = [];
        $reconciler->tick();
        self::assertSame([], $this->rooms->calls, 'A revision the room has had is not sent again.');

        // A process that pushes nothing, such as a console command, changed the first party.
        $this->revise($first, 4);
        $reconciler->tick();
        self::assertSame([['broadcastState', $first, $this->state($first, 4)]], $this->rooms->calls);
        self::assertSame([], $this->settled);
    }

    public function testAWorkerThatStartsAgainSendsEveryRunningPartyAgain(): void
    {
        $party = $this->party(revision: 3);
        $reconciler = $this->reconciler();
        $server = self::server();
        $reconciler->tick();
        $reconciler->onWorkerStopped(new WorkerStoppedEvent($server, 0));
        $this->rooms->calls = [];

        $reconciler->onWorkerStarted(new WorkerStartedEvent($server, 0));
        $reconciler->tick();

        self::assertSame([['broadcastState', $party, $this->state($party, 3)]], $this->rooms->calls);
    }

    public function testAPartyWhoseDeadlineHasPassedIsSettledAndItsNewRevisionSent(): void
    {
        $party = $this->party(revision: 6);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->rooms->calls = [];
        $this->due[$party] = 7;

        $reconciler->tick();

        self::assertSame([$party], $this->settled);
        self::assertSame([['broadcastState', $party, $this->state($party, 7)]], $this->rooms->calls);
    }

    public function testADueSettleThatChangesNothingTheRoomHasNotHadSendsNothing(): void
    {
        $party = $this->party(revision: 6);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->rooms->calls = [];
        $this->due[$party] = 6;

        $reconciler->tick();

        self::assertSame([$party], $this->settled);
        self::assertSame([], $this->rooms->calls);
    }

    public function testAPartyWhoseStateCannotBeReadIsLoggedRetriedOnTheNextTickAndKeepsNoOtherPartyWaiting(): void
    {
        $broken = $this->party(revision: 2);
        $healthy = $this->party(revision: 8);
        $this->unreadable[$broken] = new \RuntimeException('the database went away');
        $reconciler = $this->reconciler();

        $reconciler->tick();

        self::assertSame([['broadcastState', $healthy, $this->state($healthy, 8)]], $this->rooms->calls);
        self::assertSame(['error'], array_column($this->logger->records, 0));
        self::assertSame($broken, $this->logger->records[0][2]['session_id']);

        unset($this->unreadable[$broken]);
        $this->rooms->calls = [];
        $reconciler->tick();
        self::assertSame([['broadcastState', $broken, $this->state($broken, 2)]], $this->rooms->calls);
    }

    // --- Departed sockets ---

    /** @return iterable<string, array{LeaveReason, ?string}> why a member's participation ended, and the notice they get */
    public static function leaveReasons(): iterable
    {
        yield 'left' => [LeaveReason::Left, 'left'];
        yield 'removed by the host' => [LeaveReason::Removed, 'removed'];
        yield 'removed by an administrator' => [LeaveReason::RemovedByAdministrator, 'removed_by_administrator'];
        yield 'access ended' => [LeaveReason::AccessEnded, 'access_ended'];
        yield 'account deleted' => [LeaveReason::AccountDeleted, null];
    }

    #[DataProvider('leaveReasons')]
    public function testASocketWhoseUserNoLongerTakesPartGetsTheNoticeForTheRecordedReasonAndLeavesTheRoom(LeaveReason $reason, ?string $notice): void
    {
        $party = $this->party(revision: 4);
        $publicId = $this->parties[$party]->getPublicId()->toString();
        $host = Uuid::generate();
        $departed = Uuid::generate();
        $this->participation($host, $party);
        $this->participation($departed, $party, $reason);
        $this->rooms->occupants = [$party => [$host, $departed]];

        $this->reconciler()->tick();

        $expected = $notice === null ? [] : [['notify', $departed->toString(), $publicId, $notice]];
        $expected[] = ['removeMember', $party, $departed->toString(), $publicId, self::userPublicId($departed)->toString(), $reason->value];
        self::assertSame($expected, $this->rooms->callsOf('notify', 'removeMember', 'close'));
    }

    public function testTheSocketsInTheRoomOfAPartyThatEndedAreToldWhyAndTheRoomEmpties(): void
    {
        $party = $this->party(revision: 9, ended: true);
        $publicId = $this->parties[$party]->getPublicId()->toString();
        $host = Uuid::generate();
        $guest = Uuid::generate();
        $removed = Uuid::generate();
        $this->participation($host, $party, LeaveReason::PartyEnded);
        $this->participation($guest, $party, LeaveReason::PartyEnded);
        $this->participation($removed, $party, LeaveReason::Removed);
        $this->rooms->occupants = [$party => [$host, $guest, $removed]];

        $this->reconciler()->tick();

        self::assertSame([
            ['notify', $host->toString(), $publicId, 'party_ended'],
            ['notify', $guest->toString(), $publicId, 'party_ended'],
            ['notify', $removed->toString(), $publicId, 'removed'],
            ['close', $party],
        ], $this->rooms->calls);
    }

    public function testTheMembersOfAPartyAnAdministratorEndedAreToldAnAdministratorEndedIt(): void
    {
        $party = $this->party(revision: 9, ended: true, byAdministrator: true);
        $publicId = $this->parties[$party]->getPublicId()->toString();
        $host = Uuid::generate();
        $removed = Uuid::generate();
        $this->participation($host, $party, LeaveReason::PartyEnded);
        $this->participation($removed, $party, LeaveReason::RemovedByAdministrator);
        $this->rooms->occupants = [$party => [$host, $removed]];

        $this->reconciler()->tick();

        self::assertSame([
            ['notify', $host->toString(), $publicId, 'party_ended_by_administrator'],
            ['notify', $removed->toString(), $publicId, 'removed_by_administrator'],
            ['close', $party],
        ], $this->rooms->calls);
    }

    public function testTheRoomOfAPartyThatNoLongerExistsEmpties(): void
    {
        $gone = Uuid::generate()->toString();
        $this->rooms->occupants = [$gone => [Uuid::generate()]];

        $this->reconciler()->tick();

        self::assertSame([['close', $gone]], $this->rooms->calls);
    }

    public function testARoomWhoseUsersAllTakePartIsLeftAlone(): void
    {
        $party = $this->party(revision: 1);
        $host = Uuid::generate();
        $this->participation($host, $party);
        $this->rooms->occupants = [$party => [$host]];

        $this->reconciler()->tick();

        self::assertSame([], $this->rooms->callsOf('notify', 'removeMember', 'close'));
    }

    public function testADepartedUserWhoCannotBeNamedIsLoggedAndTheOthersStillLeaveTheRoom(): void
    {
        $party = $this->party(revision: 4);
        $publicId = $this->parties[$party]->getPublicId()->toString();
        $unnamed = Uuid::generate();
        $removed = Uuid::generate();
        $this->participation($unnamed, $party, LeaveReason::Left);
        $this->participation($removed, $party, LeaveReason::Removed);
        $this->rooms->occupants = [$party => [$unnamed, $removed]];

        $this->reconciler(unnamed: [$unnamed->toString()])->tick();

        // The notice goes out before the name is looked up; the sockets of the user who cannot be
        // named stay in the room until a later tick.
        self::assertSame([
            ['notify', $unnamed->toString(), $publicId, 'left'],
            ['notify', $removed->toString(), $publicId, 'removed'],
            ['removeMember', $party, $removed->toString(), $publicId, self::userPublicId($removed)->toString(), 'removed'],
        ], $this->rooms->callsOf('notify', 'removeMember', 'close'));
        self::assertSame(['error'], array_column($this->logger->records, 0));
        self::assertSame($party, $this->logger->records[0][2]['session_id']);
    }

    /**
     * @param list<string> $unnamed users whose public ID cannot be found
     */
    private function reconciler(
        ?ServerDrainStateInterface $drain = null,
        ?CoWrapper $coWrapper = null,
        array $unnamed = [],
    ): PartyRoomReconciler {
        $sessions = $this->createStub(PartySessionPortInterface::class);
        $sessions->method('findRunning')->willReturnCallback(function (): array {
            ++$this->runningQueries;
            $during = $this->duringQuery;
            $this->duringQuery = null;
            if ($during !== null) {
                $during();
            }

            return array_map(
                fn (SyncedPartySession $party): array => [
                    'id' => $party->getId(),
                    'revision' => $party->getRevision(),
                    'due' => isset($this->due[$party->getId()->toString()]),
                ],
                array_filter($this->parties, static fn (SyncedPartySession $party): bool => $party->isActive()),
            ) |> array_values(...);
        });
        $sessions->method('findByUuid')->willReturnCallback(fn (Uuid $id): ?SyncedPartySession => $this->parties[$id->toString()] ?? null);
        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('findBySessions')->willReturnCallback(fn (array $ids): array => array_values(array_filter(
            $this->participations,
            static fn (PartyParticipant $participation): bool => in_array($participation->getSessionId()->toString(), array_map(static fn (Uuid $id): string => $id->toString(), $ids), true),
        )));
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $identities->method('userPublicId')->willReturnCallback(static fn (Uuid $id): PublicId => in_array($id->toString(), $unnamed, true)
            ? throw new NotFoundException('Party user not found.')
            : self::userPublicId($id));
        $parties = $this->createStub(PartySocketInterface::class);
        $parties->method('state')->willReturnCallback(function (Uuid $id): \Closure {
            $key = $id->toString();
            if (isset($this->unreadable[$key])) {
                throw $this->unreadable[$key];
            }
            $state = $this->state($key, $this->parties[$key]->getRevision());

            return static fn (): array => $state;
        });
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SettlePartyCommand::class => [function (SettlePartyCommand $command): PartyTurnResult {
                $key = $command->sessionId->toString();
                $this->settled[] = $key;
                if (isset($this->due[$key])) {
                    $this->revise($key, $this->due[$key]);
                    unset($this->due[$key]);
                }

                return new PartyTurnResult($this->parties[$key], [], new \DateTimeImmutable());
            }],
        ]))]);

        return new PartyRoomReconciler(
            $sessions,
            $members,
            $identities,
            $this->rooms,
            $parties,
            $bus,
            $this->logger,
            $coWrapper,
            $drain,
        );
    }

    /** @return string the ID of a new stored party at the revision */
    private function party(int $revision, bool $ended = false, bool $byAdministrator = false): string
    {
        $party = SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: Uuid::generate(),
            publicId: new PublicId(),
            kind: PartyKind::WatchParty,
            hostUserId: Uuid::generate(),
            maxMembers: 10,
            revision: $revision,
            endedAt: $ended ? new \DateTimeImmutable('2026-12-12T18:00:00+00:00') : null,
            endedByAdministrator: $byAdministrator,
        ));
        $this->parties[$party->getId()->toString()] = $party;

        return $party->getId()->toString();
    }

    /** Stores the party at a new revision. */
    private function revise(string $party, int $revision): void
    {
        $state = clone $this->parties[$party]->getState();
        $state->revision = $revision;
        $this->parties[$party] = SyncedPartySession::reconstitute($state);
    }

    /** Stores the user's participation in the party, live or ended for the reason. */
    private function participation(Uuid $userId, string $party, ?LeaveReason $reason = null): void
    {
        $participation = PartyParticipant::join($userId, Uuid::fromString($party));
        if ($reason !== null) {
            $participation->leave($reason);
        }
        $this->participations[] = $participation;
    }

    /** @return array<string, mixed> the `party.state` message of the party at the revision */
    private function state(string $party, int $revision): array
    {
        return ['type' => 'party.state', 'sessionId' => $this->parties[$party]->getPublicId()->toString(), 'party' => ['revision' => $revision]];
    }

    /** A user's public ID, derived from the user's ID so every call names the same one. */
    private static function userPublicId(Uuid $id): PublicId
    {
        return new PublicId(substr(str_replace('-', '', $id->toString()), -PublicId::LENGTH));
    }

    /** The events only need an HTTP worker's server object; a process may construct one Server. */
    private static function server(): Server
    {
        $server = (new \ReflectionClass(Server::class))->newInstanceWithoutConstructor();
        $server->taskworker = false;

        return $server;
    }
}

final class PartyRoomReconcilerRecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> */
    public array $records = [];

    /** @param mixed[] $context */
    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

/** @implements ServicePool<object> */
final class PartyRoomReconcilerRecordingPool implements ServicePool
{
    /** @var list<int> the coroutines whose services were given back */
    public array $released = [];

    public function get(): object
    {
        return new \stdClass();
    }

    public function releaseFromCoroutine(int $cId): void
    {
        $this->released[] = $cId;
    }

    public function getAssignedCount(): int
    {
        return 0;
    }

    public function getFreeCount(): int
    {
        return 0;
    }

    public function getInstancesLimit(): int
    {
        return 1;
    }
}

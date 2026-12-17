<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Infrastructure\EventListener\LivePartyRoomListener;
use App\Party\Infrastructure\Swoole\PartyRoomReconciler;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Application\Port\ServerDrainStateInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Control\ServerWorkers;
use App\Shared\Infrastructure\Swoole\Drain\DrainWorkerExitSubscriber;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Infrastructure\Swoole\WebSocketRooms;
use App\Shared\Interface\Controller\WebSocketController;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStartedEvent;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Event\WorkerStoppedEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Leaving, ending and each change of the party timeline reach the live room listener, which
 * does nothing outside the web server's HTTP workers, so the routes and commands still
 * complete here. The revoke test and the socket tests put this process in the place of an
 * HTTP worker with open sockets, so the listener changes the room they fill and the party
 * messages run through the application's own controller, bus and handlers. The reconciler
 * tests run ticks of HTTP worker 0's party room reconciler on the same sockets.
 */
final class PartyLiveRoomWiringTest extends TestCase
{
    use PartyFixtures;

    private const array ANSWER_FOR_AN_UNKNOWN_PARTY = ['type' => 'error', 'message' => 'Invalid public identity', 'reason' => 'party_not_found'];

    /** @var list<array{fd: int, payload: mixed}> what the server pushed to its sockets */
    private array $pushed = [];

    /** What the reconciler built by reconciler() logged. */
    private PartyLiveRoomLog $reconcilerLog;

    public function testTheListenerHearsAJoinALeaveAnEndAndATimelineChange(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $listeners = [
            MemberJoined::class => 'onMemberJoined',
            MemberLeft::class => 'onMemberLeft',
            PartySessionEnded::class => 'onSessionEnded',
            PartyTimelineChanged::class => 'onTimelineChanged',
        ];
        foreach ($listeners as $event => $method) {
            $heard = array_filter(
                $dispatcher->getListeners($event),
                static fn (mixed $listener): bool => is_array($listener)
                    && $listener[0] instanceof LivePartyRoomListener
                    && $listener[1] === $method,
            );
            self::assertCount(1, $heard, $event . ' does not reach LivePartyRoomListener::' . $method);
        }
    }

    public function testAMemberLeavesAndTheHostEndsOverHttp(): void
    {
        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $party = $this->party($host);
        $this->invite($host, $guest, $party);

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $guest), 200);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/leave', $guest), 200);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/party/sessions/' . $party, $host), 200);
    }

    public function testARevokeTellsTheUserTheyWereRemovedTakesTheirSocketOutOfTheRoomAndSendsTheSocketsThatRemainTheNewState(): void
    {
        $registry = $this->liveSockets();

        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $uninvited = $this->createTestUser();
        $party = $this->party($host);
        $invitations = '/api/party/sessions/' . $party . '/invitations/';
        $this->invite($host, $guest, $party);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $guest), 200);

        $room = $this->room($party);
        $registry->addConnection(1, $host->getId()->toString(), 0, 'token-host');
        $registry->addConnection(2, $guest->getId()->toString(), 0, 'token-guest');
        $registry->joinRoom($room, 1);
        $registry->joinRoom($room, 2);
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));

        // A user who is not a member leaves nothing, so the room hears nothing.
        self::assertSame(204, $this->authenticatedRequest('DELETE', $invitations . $uninvited->getPublicId()->toString(), $host)->getStatusCode());
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertSame([], self::kinds($this->pushed));

        $revision = $this->session($party, $host)['revision'];
        self::assertSame(204, $this->authenticatedRequest('DELETE', $invitations . $guest->getPublicId()->toString(), $host)->getStatusCode());

        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame([[2, 'party.notice'], [1, 'party.member_event'], [1, 'party.state']], self::kinds($this->pushed));
        self::assertSame(['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'removed'], $this->pushed[0]['payload']);
        self::assertSame([
            'type' => 'party.member_event',
            'sessionId' => $party,
            'action' => 'leave',
            'userId' => $guest->getPublicId()->toString(),
            'reason' => 'removed',
        ], $this->pushed[1]['payload']);
        // The removal is a turn on the party: the room reads the next revision, without the guest.
        $state = $this->pushed[2]['payload']['party'];
        self::assertSame($revision + 1, $state['revision']);
        self::assertSame([$host->getPublicId()->toString()], array_column($state['members'], 'userId'));
    }

    public function testPartyJoinOverTheSocketAdmitsOnlyAMemberOrAnInvitedUserAndTellsEveryoneElseWhy(): void
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);

        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $uninvited = $this->createTestUser();
        $party = $this->party($host);
        $this->invite($host, $guest, $party);
        $room = $this->room($party);
        foreach ([1 => $host, 2 => $guest, 3 => $uninvited] as $fd => $user) {
            $controller->onOpen($fd, $user->getId()->toString(), 'token-' . $fd, null);
        }

        // An unknown party gets the frame for an unknown public identity; a user who is neither a
        // member nor invited is told they are not invited.
        self::assertSame([['fd' => 3, 'payload' => self::ANSWER_FOR_AN_UNKNOWN_PARTY]], $this->partyJoin($controller, 3, (new PublicId())->toString()));
        self::assertSame([['fd' => 3, 'payload' => [
            'type' => 'error',
            'message' => 'You are not invited to this party. Ask to join, and the host can let you in.',
            'reason' => 'party_not_invited',
        ]]], $this->partyJoin($controller, 3, $party));
        self::assertSame([], $registry->getRoomMembers($room));

        self::assertSame(
            ['fd' => 1, 'payload' => ['type' => 'party.joined', 'sessionId' => $party, 'role' => 'host']],
            $this->partyJoin($controller, 1, $party)[0],
        );
        self::assertSame([1], $registry->getRoomMembers($room));

        $told = ['type' => 'party.member_event', 'sessionId' => $party, 'action' => 'join', 'userId' => $guest->getPublicId()->toString(), 'role' => 'member'];
        $frames = $this->partyJoin($controller, 2, $party);
        // The host's socket in the room hears the party's new state. The joiner's socket, not yet in
        // the room, hears that the account joined; it is then told it joined, and gets the party's
        // state, before both hear who joined, in the registry's unordered room order.
        self::assertSame([[1, 'party.state'], [2, 'party.notice'], [2, 'party.joined'], [2, 'party.state']], array_slice(self::kinds($frames), 0, 4));
        self::assertEqualsCanonicalizing([[1, 'party.member_event'], [2, 'party.member_event']], array_slice(self::kinds($frames), 4));
        self::assertSame($frames[3]['payload']['party']['revision'], $frames[0]['payload']['party']['revision']);
        self::assertSame(['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'joined'], $frames[1]['payload']);
        self::assertSame(['type' => 'party.joined', 'sessionId' => $party, 'role' => 'member'], $frames[2]['payload']);
        self::assertSame($party, $frames[3]['payload']['party']['publicId']);
        self::assertSame($told, $frames[4]['payload']);
        self::assertSame($told, $frames[5]['payload']);
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertEqualsCanonicalizing(
            [$host->getPublicId()->toString(), $guest->getPublicId()->toString()],
            array_column($this->session($party, $host)['members'], 'userId'),
        );

        // A revoked member is out of the room and is told the host removed them.
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/party/sessions/' . $party . '/invitations/' . $guest->getPublicId()->toString(), $host)->getStatusCode());
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame([['fd' => 2, 'payload' => [
            'type' => 'error',
            'message' => 'The host removed you from the party. Ask the host to invite you again.',
            'reason' => 'party_removed_by_host',
        ]]], $this->partyJoin($controller, 2, $party));
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame([$host->getPublicId()->toString()], array_column($this->session($party, $host)['members'], 'userId'));
    }

    public function testPartyJoinOverTheSocketIsRefusedByAFullPartyExceptForItsMembersAndByAnEndedPartyForAll(): void
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);

        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $late = $this->createTestUser();
        $party = $this->party($host, maxMembers: 2);
        $this->invite($host, $guest, $party);
        $this->invite($host, $late, $party);
        $room = $this->room($party);
        foreach ([1 => $host, 2 => $guest, 3 => $late] as $fd => $user) {
            $controller->onOpen($fd, $user->getId()->toString(), 'token-' . $fd, null);
        }

        // The guest takes the party's second and last place.
        self::assertSame('party.joined', self::answer($this->partyJoin($controller, 2, $party), 2, 'party.joined')['type']);
        self::assertSame([['fd' => 3, 'payload' => self::refusal(PartyRefusal::Full, 'party_full')]], $this->partyJoin($controller, 3, $party));
        // The host and the member return to the full party and are let in.
        foreach ([1 => 'host', 2 => 'member'] as $fd => $role) {
            self::assertSame(
                ['type' => 'party.joined', 'sessionId' => $party, 'role' => $role],
                self::answer($this->partyJoin($controller, $fd, $party), $fd, 'party.joined'),
            );
        }
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/party/sessions/' . $party, $host), 200);
        self::assertSame([], $registry->getRoomMembers($room));

        foreach ([1, 2, 3] as $fd) {
            self::assertSame([['fd' => $fd, 'payload' => self::refusal(PartyRefusal::Ended, 'party_ended')]], $this->partyJoin($controller, $fd, $party));
        }
        self::assertSame([], $registry->getRoomMembers($room));
    }

    public function testWithPartiesSwitchedOffANewJoinIsRefusedWhileTheRunningPartyPlaysOn(): void
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);
        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $party = $this->party($host);
        $this->invite($host, $guest, $party);
        $room = $this->room($party);
        $controller->onOpen(1, $host->getId()->toString(), 'token-1', null);
        $controller->onOpen(2, $guest->getId()->toString(), 'token-2', null);
        self::assertSame('party.joined', $this->partyJoin($controller, 1, $party)[0]['payload']['type']);

        $this->switchPartiesOff();

        $http = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $guest), 409, 'error');
        self::assertSame('parties_switched_off', $http['error']['details']['reason']);
        self::assertSame([['fd' => 2, 'payload' => self::refusal(PartyRefusal::SwitchedOff, 'parties_switched_off')]], $this->partyJoin($controller, 2, $party));
        self::assertSame([1], $registry->getRoomMembers($room));

        // The host is a member already: the socket enters the room again, and the host steers on.
        self::assertSame(
            ['type' => 'party.joined', 'sessionId' => $party, 'role' => 'host'],
            self::answer($this->partyJoin($controller, 1, $party), 1, 'party.joined'),
        );
        $started = self::reply($this->command($controller, 1, $party, 'start'), 1);
        self::assertSame('item_start', $started['party']['stateDeadlineKind']);
        $item = $started['party']['currentItem']['publicId'];
        $loaded = $this->send($controller, 1, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        self::assertSame('playing', self::reply($loaded, 1)['party']['playbackState']);
        self::assertSame('paused', self::reply($this->command($controller, 1, $party, 'pause'), 1)['party']['playbackState']);
        self::assertSame('paused', $this->session($party, $host)['playbackState']);
        self::assertSame([$host->getPublicId()->toString()], array_column($this->session($party, $host)['members'], 'userId'));
    }

    public function testASizeLimitLoweredBelowARunningPartyRefusesTheNextJoinAndRemovesNobody(): void
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);
        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $second = $this->createTestUser();
        $late = $this->createTestUser();
        $party = $this->party($host);
        foreach ([$guest, $second, $late] as $user) {
            $this->invite($host, $user, $party);
        }
        $this->join($guest, $party);
        $this->join($second, $party);
        $members = [$host->getPublicId()->toString(), $guest->getPublicId()->toString(), $second->getPublicId()->toString()];

        $this->setServerSettings(['party.max_members' => 2]);

        $http = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $late), 409, 'error');
        self::assertSame('party_full', $http['error']['details']['reason']);
        $controller->onOpen(4, $late->getId()->toString(), 'token-4', null);
        self::assertSame([['fd' => 4, 'payload' => self::refusal(PartyRefusal::Full, 'party_full')]], $this->partyJoin($controller, 4, $party));
        self::assertSame([], $registry->getRoomMembers($this->room($party)));
        self::assertEqualsCanonicalizing($members, array_column($this->session($party, $host)['members'], 'userId'), 'Nobody left the party.');
        // A member already holds a place, so they still get back in.
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $second), 200);
    }

    public function testTheReconcilerRunsInTheWebServersWorkersAndTheDrainStopsIt(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        foreach ([WorkerStartedEvent::NAME => 'onWorkerStarted', WorkerStoppedEvent::NAME => 'onWorkerStopped'] as $event => $method) {
            $heard = array_filter(
                $dispatcher->getListeners($event),
                static fn (mixed $listener): bool => is_array($listener)
                    && $listener[0] instanceof PartyRoomReconciler
                    && $listener[1] === $method,
            );
            self::assertCount(1, $heard, $event . ' does not reach PartyRoomReconciler::' . $method);
        }

        // The tick hands its pooled services back and stands still during a drain only with these.
        $reconciler = array_values(array_filter(
            $dispatcher->getListeners(WorkerStartedEvent::NAME),
            static fn (mixed $listener): bool => is_array($listener) && $listener[0] instanceof PartyRoomReconciler,
        ))[0][0];
        $coWrapper = (new \ReflectionProperty($reconciler, 'coWrapper'))->getValue($reconciler);
        $drainState = (new \ReflectionProperty($reconciler, 'drain'))->getValue($reconciler);
        self::assertInstanceOf(CoWrapper::class, $coWrapper);
        self::assertInstanceOf(ServerDrainStateInterface::class, $drainState);

        $drain = self::getContainer()->get(DrainWorkerExitSubscriber::class);
        self::assertInstanceOf(DrainWorkerExitSubscriber::class, $drain);
        $timers = (new \ReflectionProperty($drain, 'workerTimers'))->getValue($drain);
        self::assertIsIterable($timers);
        $reconcilers = array_filter(iterator_to_array($timers, false), static fn (object $timer): bool => $timer instanceof PartyRoomReconciler);
        self::assertCount(1, $reconcilers, 'The drain does not clear the party room reconciler\'s timer.');
    }

    public function testACommandOverHttpSendsEverySocketInTheRoomThePartysNewStateAtOnce(): void
    {
        [, $registry, $party, $host] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();

        $answer = $this->assertJsonResponse(
            $this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/commands', $host, ['requestId' => Uuid::v4()->toString(), 'action' => 'start']),
            200,
            'data',
        )['data'];

        // No reconciler runs in this test: the request itself sent the state, in the registry's
        // unordered room order.
        self::assertEqualsCanonicalizing([[1, 'party.state'], [2, 'party.state']], self::kinds($this->pushed));
        foreach ($this->pushed as $frame) {
            self::assertSame($party, $frame['payload']['sessionId']);
            self::assertSame($answer['revision'], $frame['payload']['party']['revision']);
            self::assertSame('item_start', $frame['payload']['party']['stateDeadlineKind']);
        }
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($this->room($party)));
    }

    public function testAMemberRemovedOutsideTheWebServerIsToldByTheNextReconcilerTickAndLeavesTheRoom(): void
    {
        [, $registry, $party, , $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->pushed = [];

        // This ends the participation as a process outside the web server, such as
        // app:party:member:remove, does: the change is stored, and nothing is pushed.
        $members = self::getContainer()->get(PartyMemberPortInterface::class);
        self::assertInstanceOf(PartyMemberPortInterface::class, $members);
        self::assertTrue($members->leave($guest->getId(), $this->partyId($party), LeaveReason::RemovedByAdministrator));
        self::assertSame([], $this->pushed);
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));

        $reconciler->tick();

        self::assertSame(
            [['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'removed_by_administrator']],
            self::payloadsTo($this->pushed, 2),
            'The removed member hears why, and nothing of the party after that.',
        );
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame(
            ['type' => 'party.member_event', 'sessionId' => $party, 'action' => 'leave', 'userId' => $guest->getPublicId()->toString(), 'reason' => 'removed_by_administrator'],
            self::answer($this->pushed, 1, 'party.member_event'),
        );
        self::assertSame([], $this->reconcilerLog->records);
    }

    public function testALeaveOverHttpWhoseListenerFailsSucceedsAndTheNextReconcilerTickTakesTheMemberOutOfTheRoom(): void
    {
        [, $registry, $party, $host, $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $listenerLog = $this->roomListenerWhoseMemberReadsFail();
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->pushed = [];

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/leave', $guest), 200);

        // The turn's later events still went out: the host's socket heard the party without the guest.
        self::assertSame([$host->getPublicId()->toString()], array_column(self::answer($this->pushed, 1, 'party.state')['party']['members'], 'userId'));
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertSame(['error'], array_column($listenerLog->records, 0));

        $this->pushed = [];
        $reconciler->tick();

        self::assertSame([['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'left']], self::payloadsTo($this->pushed, 2));
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame(
            ['type' => 'party.member_event', 'sessionId' => $party, 'action' => 'leave', 'userId' => $guest->getPublicId()->toString(), 'reason' => 'left'],
            self::answer($this->pushed, 1, 'party.member_event'),
        );
        self::assertSame([], $this->reconcilerLog->records);
    }

    public function testAnEndOverHttpWhoseListenerFailsSucceedsAndTheNextReconcilerTickTellsTheMembersAndEmptiesTheRoom(): void
    {
        [, $registry, $party, $host] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $listenerLog = $this->roomListenerWhoseMemberReadsFail();

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/party/sessions/' . $party, $host), 200);

        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertSame(['error'], array_column($listenerLog->records, 0));
        self::assertFalse($this->session($party, $host)['isActive']);

        $reconciler = $this->reconciler();
        $this->pushed = [];
        $reconciler->tick();

        $ended = ['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'party_ended'];
        self::assertSame([$ended], self::payloadsTo($this->pushed, 1));
        self::assertSame([$ended], self::payloadsTo($this->pushed, 2));
        self::assertSame([], $registry->getRoomMembers($room));
        self::assertSame([], $this->reconcilerLog->records);
    }

    public function testADeadlineThatFallsDueWithNoRequestIsSettledAndSentByTheReconciler(): void
    {
        [$controller, , $party] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $started = self::reply($this->command($controller, 1, $party, 'start'), 1)['party'];
        self::assertSame('item_start', $started['stateDeadlineKind']);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->pushed = [];

        // The wait for the players to load the item runs out, and no request comes.
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            "UPDATE party_sessions SET state_deadline_at = clock_timestamp() - interval '1 second', deadline_at = clock_timestamp() - interval '1 second' WHERE public_id = :party",
            ['party' => $party],
        );
        $reconciler->tick();

        // Read as stored: the party read over HTTP would itself settle the party and push.
        $stored = $connection->fetchAssociative('SELECT play_state, state_deadline_kind, revision FROM party_sessions WHERE public_id = :party', ['party' => $party]);
        self::assertIsArray($stored);
        self::assertSame('playing', $stored['play_state']);
        self::assertNull($stored['state_deadline_kind']);
        self::assertGreaterThan($started['revision'], (int) $stored['revision']);
        foreach ([1, 2] as $fd) {
            $states = self::payloadsTo($this->pushed, $fd);
            self::assertNotSame([], $states, sprintf('Socket %d heard nothing of the settled deadline.', $fd));
            foreach ($states as $state) {
                self::assertSame('party.state', $state['type']);
                self::assertSame('playing', $state['party']['playbackState']);
                self::assertSame((int) $stored['revision'], $state['party']['revision']);
            }
        }
        self::assertSame([], $this->reconcilerLog->records);
    }

    public function testALoneMemberWhoseReportsStopTurnsAwayAndThePartyEndsTenMinutesLaterWithNoRequest(): void
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);
        $host = $this->createTestUser();
        $party = $this->party($host);
        $room = $this->room($party);
        $controller->onOpen(1, $host->getId()->toString(), 'token-1', null);
        self::answer($this->partyJoin($controller, 1, $party), 1, 'party.joined');
        $item = self::reply($this->command($controller, 1, $party, 'start'), 1)['party']['currentItem']['publicId'];
        $loaded = $this->send($controller, 1, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        self::assertSame('playing', self::reply($loaded, 1)['party']['playbackState']);
        $reconciler = $this->reconciler();
        $reconciler->tick();
        $this->pushed = [];

        // The member's reports stop, and their lease runs out.
        $this->leaseRanOut($party, $host, secondsAgo: 1);
        $reconciler->tick();

        $away = self::reply($this->pushed, 1)['party'];
        self::assertSame('away', array_column($away['members'], 'state', 'userId')[$host->getPublicId()->toString()]);
        self::assertTrue($away['isActive']);
        self::assertSame('playing', $away['playbackState']);
        self::assertSame([1], $registry->getRoomMembers($room));

        // A second short of ten minutes after the lease ran out, the party still runs.
        $this->leaseRanOut($party, $host, secondsAgo: 599);
        $reconciler->tick();
        self::assertTrue($this->session($party, $host)['isActive']);
        self::assertSame([1], $registry->getRoomMembers($room));

        $this->pushed = [];
        $this->leaseRanOut($party, $host, secondsAgo: 601);
        $reconciler->tick();

        self::assertSame(['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'party_ended'], self::answer($this->pushed, 1, 'party.notice'));
        self::assertSame([], $registry->getRoomMembers($room));
        self::assertFalse($this->session($party, $host)['isActive']);
        self::assertSame([], $this->reconcilerLog->records);
    }

    public function testAClientThatReconnectsReadsTheCurrentStateOverHttpWhicheverPushesItMissed(): void
    {
        [$controller, , $party, , $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $controller->onClose(2);

        // The member's socket is gone while the party changes twice.
        $started = self::reply($this->command($controller, 1, $party, 'start'), 1);
        $paused = self::reply($this->command($controller, 1, $party, 'pause'), 1);
        self::assertGreaterThan($started['revision'], $paused['revision']);
        self::assertSame([], self::payloadsTo($this->pushed, 2));

        // Back on a new socket, the client reads the party over HTTP before anything is pushed to it.
        $controller->onOpen(6, $guest->getId()->toString(), 'token-6', null);
        $read = $this->session($party, $guest);
        self::assertSame($paused['revision'], $read['revision']);
        self::assertSame('paused', $read['playbackState']);
        self::assertSame($paused['party']['currentItem'], $read['currentItem']);

        $rejoined = self::reply($this->partyJoin($controller, 6, $party), 6);
        self::assertGreaterThanOrEqual($read['revision'], $rejoined['party']['revision']);
    }

    /**
     * The request ID an error answer echoes: every message these tests send carries a UUID one or none.
     *
     * @param array<string, mixed> $message
     * @return array{requestId?: mixed}
     */
    private static function echoed(array $message): array
    {
        return array_key_exists('requestId', $message) ? ['requestId' => $message['requestId']] : [];
    }

    /** @return array{type: string, message: string, reason: string} the socket's answer to a refused party command */
    private static function refusal(PartyRefusal $refusal, string $code): array
    {
        return ['type' => 'error', 'message' => (new PartyRefusedException($refusal))->getMessage(), 'reason' => $code];
    }

    private function switchPartiesOff(): void
    {
        $this->setServerSettings(['party.enabled' => false]);
    }

    /** @param array<string, bool|int> $settings */
    private function setServerSettings(array $settings): void
    {
        $response = $this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => $settings]);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the message without the party it names, and what an unknown party answers */
    public static function messagesThatNameAParty(): iterable
    {
        yield 'leave' => [['type' => 'party.leave'], 'Invalid public identity'];
        yield 'play' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001', 'action' => 'play', 'position' => 30.5], 'Invalid public identity'];
        yield 'pause' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000002', 'action' => 'pause'], 'Invalid public identity'];
        yield 'seek' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000003', 'action' => 'seek', 'position' => 12.5], 'Invalid public identity'];
        yield 'step out' => [['type' => 'party.step', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000004'], 'Invalid public identity'];
        yield 'return' => [['type' => 'party.return', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000005'], 'Invalid public identity'];
        yield 'report' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'buffering'], 'Invalid public identity'];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('messagesThatNameAParty')]
    public function testAPartyMessageFromAUserWhoIsNotAMemberGetsTheFrameOfAnUnknownPartyAndTheRoomHearsNothing(array $message, string $answer): void
    {
        [$controller, $registry, $party, $host, , $outsiders] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $stored = $this->stored($party, $host);

        foreach (array_keys($outsiders) as $fd) {
            $missing = $this->send($controller, $fd, [...$message, 'sessionId' => (new PublicId())->toString()]);
            $hidden = $this->send($controller, $fd, [...$message, 'sessionId' => $party]);

            // One frame, to the sender alone: the two sockets in the party's room hear nothing.
            self::assertSame([['fd' => $fd, 'payload' => ['type' => 'error', 'message' => $answer, 'reason' => 'party_not_found', ...self::echoed($message)]]], $missing);
            self::assertSame($missing, $hidden);
            self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
            self::assertSame($stored, $this->stored($party, $host));
        }
    }

    /** @return iterable<string, array{string}> what a user asks of a party that would change it or tell its room */
    public static function requestsThatWouldChangeAParty(): iterable
    {
        $requests = ['leaving', 'steering playback', 'stepping out', 'reporting playback', 'ending the party', 'handing the host role to a member', 'setting playback preferences', 'revoking a member'];

        foreach ($requests as $request) {
            yield $request => [$request];
        }
    }

    #[DataProvider('requestsThatWouldChangeAParty')]
    public function testARequestFromAUserWhoIsNotAMemberReachesNoSocketInThePartysRoom(string $request): void
    {
        [, $registry, $party, $host, $guest, $outsiders] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $stored = $this->stored($party, $host);
        [$method, $path, $body] = [
            'leaving' => ['POST', '/leave', []],
            'steering playback' => ['POST', '/commands', ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000006', 'action' => 'pause']],
            'stepping out' => ['POST', '/step-out', ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000007']],
            'reporting playback' => ['POST', '/reports', ['deviceId' => 'phone', 'health' => 'buffering']],
            'ending the party' => ['DELETE', '', []],
            'handing the host role to a member' => ['POST', '/members/transfer-host', ['newHostUserId' => $guest->getPublicId()->toString()]],
            'setting playback preferences' => ['PATCH', '/members/me', ['audioProfileId' => 'stereo']],
            'revoking a member' => ['DELETE', '/invitations/' . $guest->getPublicId()->toString(), []],
        ][$request];

        foreach ($outsiders as $user) {
            $this->pushed = [];

            $this->assertJsonResponse($this->authenticatedRequest($method, '/api/party/sessions/' . $party . $path, $user, $body), 404);

            self::assertSame([], $this->pushed);
            self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
            self::assertSame($stored, $this->stored($party, $host));
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the malformed party message without the party it names, and what its sender is told */
    public static function malformedPartyMessages(): iterable
    {
        yield 'an unknown action' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000008', 'action' => 'rewind'], '"rewind" is no party action.'];
        // Joining has a message of its own; a command does not act on it.
        yield 'join as the action' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000009', 'action' => 'join'], '"join" is no party action.'];
        yield 'a text position' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-00000000000a', 'action' => 'seek', 'position' => '12.5'], '"position" must be a number.'];
        yield 'a report without a health' => [['type' => 'party.report', 'deviceId' => 'phone'], '"health" must be a string.'];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('malformedPartyMessages')]
    public function testAMalformedPartyMessageGetsTheSameAnswerForTheHostsPartyAndAnUnknownOneAndChangesNothing(array $message, string $answer): void
    {
        [$controller, $registry, $party, $host] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $stored = $this->stored($party, $host);

        $missing = $this->send($controller, 1, [...$message, 'sessionId' => (new PublicId())->toString()]);
        $real = $this->send($controller, 1, [...$message, 'sessionId' => $party]);

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'error', 'message' => $answer, 'reason' => 'invalid_message', ...self::echoed($message)]]], $missing);
        self::assertSame($missing, $real);
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertSame($stored, $this->stored($party, $host));
    }

    public function testAHostsCommandsOverTheSocketSteerThePartyAndAMembersPauseStepsThemOut(): void
    {
        [$controller, , $party, $host, $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();

        // A member without control who pauses plays on their own; the party is not paused.
        $frames = $this->command($controller, 2, $party, 'pause');
        $state = self::reply($frames, 2);
        self::assertSame('stopped', $state['party']['playbackState']);
        self::assertSame('stepped_out', array_column($state['party']['members'], 'state', 'userId')[$guest->getPublicId()->toString()]);
        self::assertEqualsCanonicalizing([[1, 'party.state'], [2, 'party.state']], array_slice(self::kinds($frames), 0, 2), 'The room hears the change, in the registry\'s unordered room order.');
        self::assertSame([[2, 'party.state']], array_slice(self::kinds($frames), 2), 'The sender then gets its answer.');

        // The host starts the item; with the member stepped out, the host's player alone is waited for.
        $started = self::reply($this->command($controller, 1, $party, 'start'), 1);
        self::assertSame('item_start', $started['party']['stateDeadlineKind']);
        $item = $started['party']['currentItem']['publicId'];
        $loaded = $this->send($controller, 1, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        self::assertSame('playing', self::reply($loaded, 1)['party']['playbackState']);

        $frames = $this->send($controller, 1, ['type' => 'party.command', 'sessionId' => $party, 'requestId' => Uuid::v4()->toString(), 'action' => 'seek', 'position' => 12]);
        $seek = self::reply($frames, 1);
        self::assertEquals(12.0, $seek['party']['anchorPosition']);
        self::assertSame($seek['revision'], $seek['party']['revision']);
        foreach ([1, 2] as $fd) {
            // At once, from the request itself: no reconciler runs in this test.
            $broadcast = self::roomState($frames, $fd);
            self::assertSame($party, $broadcast['sessionId']);
            self::assertSame('playing', $broadcast['party']['playbackState']);
            self::assertEquals(12.0, $broadcast['party']['anchorPosition'], 'The room hears the stored anchor.');
            self::assertSame($seek['revision'], $broadcast['party']['revision'], 'The room hears the revision the seek produced.');
        }

        $paused = self::reply($this->command($controller, 1, $party, 'pause'), 1)['party'];
        self::assertSame('paused', $paused['playbackState']);
        // The pause anchors the timeline where it had run to since the seek, which the test reaches within a second.
        self::assertGreaterThanOrEqual(12.0, $paused['anchorPosition']);
        self::assertLessThan(13.0, $paused['anchorPosition']);
        self::assertSame('paused', $this->session($party, $host)['playbackState']);
    }

    public function testAClockSampleOverTheSocketIsOnTheClockOfThePartysAnchor(): void
    {
        [$controller, , $party] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $anchored = self::reply($this->command($controller, 1, $party, 'start'), 1)['party']['anchorAt'];

        $frames = $this->send($controller, 2, ['type' => 'party.time', 'clientTime' => 1765540800000]);

        self::assertCount(1, $frames);
        self::assertSame(2, $frames[0]['fd']);
        self::assertSame(['type', 'serverTime', 'clientTime'], array_keys($frames[0]['payload']));
        self::assertSame(1765540800000, $frames[0]['payload']['clientTime']);
        self::assertGreaterThanOrEqual(new \DateTimeImmutable($anchored), new \DateTimeImmutable($frames[0]['payload']['serverTime']));
    }

    public function testPartyLeaveOverTheSocketTakesAMemberAndThenTheHostOutOfThePartyAndItsRoom(): void
    {
        [$controller, $registry, $party, $host, $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $room = $this->room($party);
        $second = $this->createTestUser();
        $this->invite($host, $second, $party);
        $controller->onOpen(5, $second->getId()->toString(), 'token-5', null);
        self::answer($this->send($controller, 5, ['type' => 'party.join', 'sessionId' => $party]), 5, 'party.joined');
        $left = static fn (User $user): array => ['type' => 'party.member_event', 'sessionId' => $party, 'action' => 'leave', 'userId' => $user->getPublicId()->toString(), 'reason' => 'left'];

        // The leaver's socket is told it left; the sockets left in the room hear that they left, and the party's new state.
        $frames = $this->send($controller, 2, ['type' => 'party.leave', 'sessionId' => $party]);
        self::assertSame(['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'left'], self::answer($frames, 2, 'party.notice'));
        self::assertSame($left($guest), self::answer($frames, 1, 'party.member_event'));
        self::assertSame($left($guest), self::answer($frames, 5, 'party.member_event'));
        self::assertEqualsCanonicalizing([[2, 'party.notice'], [1, 'party.member_event'], [1, 'party.state'], [5, 'party.member_event'], [5, 'party.state']], self::kinds($frames));
        self::assertEqualsCanonicalizing([1, 5], $registry->getRoomMembers($room));
        self::assertEqualsCanonicalizing(
            [$host->getPublicId()->toString(), $second->getPublicId()->toString()],
            array_column($this->session($party, $host)['members'], 'userId'),
        );

        $frames = $this->send($controller, 1, ['type' => 'party.leave', 'sessionId' => $party]);
        self::assertSame(['fd' => 1, 'payload' => ['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'left']], $frames[0]);
        self::assertSame(['fd' => 5, 'payload' => $left($host)], $frames[1]);
        self::assertSame([[1, 'party.notice'], [5, 'party.member_event'], [5, 'party.state']], self::kinds($frames));
        self::assertSame([5], $registry->getRoomMembers($room));
        $session = $this->session($party, $second);
        self::assertSame($second->getPublicId()->toString(), $session['hostUserId']);
        self::assertSame([$second->getPublicId()->toString()], array_column($session['members'], 'userId'));
    }

    public function testALeaveFromOneSocketTellsEveryOtherSocketOfTheAccountThatItLeft(): void
    {
        [$controller, $registry, $party, , $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        // Another tab of the guest's, open but not following the party.
        $controller->onOpen(7, $guest->getId()->toString(), 'token-7', null);

        $frames = $this->send($controller, 2, ['type' => 'party.leave', 'sessionId' => $party]);

        $left = ['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'left'];
        self::assertEqualsCanonicalizing([['fd' => 2, 'payload' => $left], ['fd' => 7, 'payload' => $left]], self::notices($frames), 'Every socket of the guest hears that they left, and no other socket does.');
        self::assertSame([1], $registry->getRoomMembers($this->room($party)));
    }

    public function testAJoinTellsTheAccountsSocketsOutsideThePartysRoomThatItJoinedAndNoneInTheRoom(): void
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);
        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $controller->onOpen(1, $host->getId()->toString(), 'token-1', null);
        $this->pushed = [];

        // Starting a party joins it: the host's open tab hears so.
        $party = $this->party($host);
        $joined = ['type' => 'party.notice', 'sessionId' => $party, 'notice' => 'joined'];
        self::assertSame([['fd' => 1, 'payload' => $joined]], self::notices($this->pushed));
        self::answer($this->partyJoin($controller, 1, $party), 1, 'party.joined');
        $this->invite($host, $guest, $party);

        // The guest joins from one socket, has another tab open outside the room, and a third
        // socket that entered the room meanwhile, as a second tab's join can.
        foreach ([2, 3, 4] as $fd) {
            $controller->onOpen($fd, $guest->getId()->toString(), 'token-' . $fd, null);
        }
        $registry->joinRoom($this->room($party), 4);

        $frames = $this->partyJoin($controller, 2, $party);

        self::assertEqualsCanonicalizing([['fd' => 2, 'payload' => $joined], ['fd' => 3, 'payload' => $joined]], self::notices($frames), 'The guest\'s sockets outside the room hear that the guest joined; the one in the room and the host\'s do not.');
        self::answer($frames, 2, 'party.joined');
        self::assertEqualsCanonicalizing([1, 2, 4], $registry->getRoomMembers($this->room($party)));
    }

    public function testEachSocketSeesTheFollowingDeviceOfItsOwnUserAndNoOtherMembers(): void
    {
        [$controller, , $party, $host, $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $hostId = $host->getPublicId()->toString();
        $guestId = $guest->getPublicId()->toString();
        $devices = static fn (array $message): array => array_column($message['party']['members'], 'followDevice', 'userId');

        // A member without a following device adopts the first device that reports.
        $this->send($controller, 1, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'host-tv', 'health' => 'in_sync']);
        $this->send($controller, 2, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'guest-phone', 'health' => 'in_sync']);

        $frames = $this->command($controller, 1, $party, 'start');
        foreach (['the room\'s state' => self::roomState($frames, 1), 'the answer' => self::reply($frames, 1)] as $message => $state) {
            self::assertSame('host-tv', $devices($state)[$hostId], 'The host reads their own device in ' . $message . '.');
            self::assertNull($devices($state)[$guestId], 'The host reads the guest\'s device in ' . $message . '.');
        }
        $guestState = self::roomState($frames, 2);
        self::assertNull($devices($guestState)[$hostId], 'The guest reads the host\'s device in the room\'s state.');
        self::assertSame('guest-phone', $devices($guestState)[$guestId]);

        // Another tab of the guest's enters the room and reads which of the guest's devices plays.
        $controller->onOpen(6, $guest->getId()->toString(), 'token-6', null);
        $entered = self::answer($this->partyJoin($controller, 6, $party), 6, 'party.state');
        self::assertNull($devices($entered)[$hostId]);
        self::assertSame('guest-phone', $devices($entered)[$guestId]);
    }

    public function testAHostWhoLeavesHandsThePartyAndItsPlaybackToTheEarliestMember(): void
    {
        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $party = $this->party($host);
        $sessionId = Uuid::fromString((string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM party_sessions WHERE public_id = :publicId', ['publicId' => $party]));
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $this->invite($host, $guest, $party);

        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $guest), 200);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/leave', $host), 200);
        self::assertSame($guest->getPublicId()->toString(), $this->session($party, $guest)['hostUserId']);

        try {
            $bus->dispatch(new SteerPartyCommand($sessionId, $host->getId(), Uuid::v4(), PartyAction::Start));
            self::fail('The departed host still steered the party.');
        } catch (HandlerFailedException $refused) {
            self::assertInstanceOf(PartyNotFoundException::class, HandlerFailure::cause($refused));
        }
        self::assertNull($this->session($party, $guest)['stateDeadlineKind']);

        $bus->dispatch(new SteerPartyCommand($sessionId, $guest->getId(), Uuid::v4(), PartyAction::Start));
        self::assertSame('item_start', $this->session($party, $guest)['stateDeadlineKind']);
    }

    public function testPublicPartyOutputProjectsNestedIdentitiesAndRejectsTheInternalAddress(): void
    {
        $host = $this->createTestUser();
        $publicId = $this->party($host);
        $internalId = $this->entityManager->getConnection()->fetchOne('SELECT id FROM party_sessions WHERE public_id = :publicId', ['publicId' => $publicId]);
        $response = $this->authenticatedRequest('GET', '/api/party/sessions/' . $publicId, $host);
        $output = $this->assertJsonResponse($response, 200, 'data')['data'];

        self::assertSame($publicId, $output['publicId']);
        self::assertSame($host->getPublicId()->toString(), $output['hostUserId']);
        self::assertSame($host->getPublicId()->toString(), $output['members'][0]['userId']);
        self::assertSame($publicId, $output['members'][0]['sessionId']);
        self::assertArrayNotHasKey('uuid', $output);
        self::assertArrayNotHasKey('uuid', $output['members'][0]);
        self::assertStringNotContainsString($host->getId()->toString(), (string) $response->getContent());
        self::assertStringNotContainsString($internalId, (string) $response->getContent());
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/party/sessions/' . $internalId, $host), 404);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $internalId . '/join', $host), 404);
    }

    /**
     * The socket sends a playback command for the party with a new request ID.
     *
     * @return list<array{fd: int, payload: mixed}>
     */
    private function command(WebSocketController $controller, int $fd, string $party, string $action): array
    {
        return $this->send($controller, $fd, ['type' => 'party.command', 'sessionId' => $party, 'requestId' => Uuid::v4()->toString(), 'action' => $action]);
    }

    /**
     * The one frame of the type pushed to the socket.
     *
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return array<string, mixed>
     */
    private static function answer(array $frames, int $fd, string $type): array
    {
        $matching = array_values(array_filter($frames, static fn (array $frame): bool => $frame['fd'] === $fd && ($frame['payload']['type'] ?? null) === $type));
        self::assertCount(1, $matching, sprintf('Socket %d got %d %s frames among %s.', $fd, count($matching), $type, json_encode(self::kinds($frames))));

        return $matching[0]['payload'];
    }

    /**
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return list<array{fd: int, payload: mixed}> the `party.notice` frames, in pushing order
     */
    private static function notices(array $frames): array
    {
        return array_values(array_filter($frames, static fn (array $frame): bool => ($frame['payload']['type'] ?? null) === 'party.notice'));
    }

    /**
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return list<array{int, string}> each frame's socket and type, in pushing order
     */
    private static function kinds(array $frames): array
    {
        return array_map(static fn (array $frame): array => [$frame['fd'], $frame['payload']['type'] ?? ''], $frames);
    }

    /**
     * The party as its member reads it, without the instant of the read.
     *
     * @return array<string, mixed>
     */
    private function stored(string $party, User $member): array
    {
        $session = $this->session($party, $member);
        unset($session['serverTime']);

        return $session;
    }

    /**
     * The socket's answer: the last `party.state` pushed to it. A socket in the party's room hears
     * the change with the room before it gets its answer.
     *
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return array<string, mixed>
     */
    private static function reply(array $frames, int $fd): array
    {
        $states = array_values(array_filter(self::payloadsTo($frames, $fd), static fn (array $payload): bool => $payload['type'] === 'party.state'));
        self::assertNotSame([], $states, sprintf('Socket %d got no party.state among %s.', $fd, json_encode(self::kinds($frames))));

        return $states[count($states) - 1];
    }

    /**
     * The one `party.state` the room sent the socket: the room's carries no request ID.
     *
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return array<string, mixed>
     */
    private static function roomState(array $frames, int $fd): array
    {
        $states = array_values(array_filter(
            self::payloadsTo($frames, $fd),
            static fn (array $payload): bool => $payload['type'] === 'party.state' && !array_key_exists('requestId', $payload),
        ));
        self::assertCount(1, $states, sprintf('Socket %d got %d party.state frames from the room among %s.', $fd, count($states), json_encode(self::kinds($frames))));

        return $states[0];
    }

    /**
     * @param list<array{fd: int, payload: mixed}> $frames
     *
     * @return list<array<string, mixed>> what was pushed to the socket, in pushing order
     */
    private static function payloadsTo(array $frames, int $fd): array
    {
        return array_map(
            static fn (array $frame): array => $frame['payload'],
            array_filter($frames, static fn (array $frame): bool => $frame['fd'] === $fd),
        ) |> array_values(...);
    }

    /**
     * The party room reconciler of HTTP worker 0, on this process's services and sockets. Built
     * without the coroutine wrapper, which works only inside the web server's coroutines.
     */
    private function reconciler(): PartyRoomReconciler
    {
        $container = self::getContainer();
        $this->reconcilerLog = new PartyLiveRoomLog();

        return new PartyRoomReconciler(
            self::service($container->get(PartySessionPortInterface::class), PartySessionPortInterface::class),
            self::service($container->get(PartyMemberPortInterface::class), PartyMemberPortInterface::class),
            self::service($container->get(PartyPublicIdentityPortInterface::class), PartyPublicIdentityPortInterface::class),
            self::service($container->get(LivePartyRoomsPortInterface::class), LivePartyRoomsPortInterface::class),
            self::service($container->get(PartySocketInterface::class), PartySocketInterface::class),
            self::service($container->get(MessageBusInterface::class), MessageBusInterface::class),
            $this->reconcilerLog,
        );
    }

    /**
     * Puts a live room listener whose reads of the party's members fail, as they do when the
     * database goes away after a turn committed, in the place of the application's for leaves
     * and ends. The application's listener still sends the room each new state.
     *
     * @return PartyLiveRoomLog what the listener logs
     */
    private function roomListenerWhoseMemberReadsFail(): PartyLiveRoomLog
    {
        $container = self::getContainer();
        $failure = new \RuntimeException('the database went away');
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $identities->method('userPublicId')->willThrowException($failure);
        $members = $this->createStub(PartyMemberPortInterface::class);
        $members->method('findByUserAndSession')->willThrowException($failure);
        $members->method('findMembersBySession')->willThrowException($failure);
        $log = new PartyLiveRoomLog();
        $failing = new LivePartyRoomListener(
            self::service($container->get(LivePartyRoomsPortInterface::class), LivePartyRoomsPortInterface::class),
            self::service($container->get(PartySessionPortInterface::class), PartySessionPortInterface::class),
            $identities,
            $members,
            self::service($container->get(PartySocketInterface::class), PartySocketInterface::class),
            $log,
        );

        $dispatcher = self::service($container->get('event_dispatcher'), EventDispatcherInterface::class);
        foreach ([MemberLeft::class => 'onMemberLeft', PartySessionEnded::class => 'onSessionEnded'] as $event => $method) {
            foreach ($dispatcher->getListeners($event) as $listener) {
                if (is_array($listener) && $listener[0] instanceof LivePartyRoomListener) {
                    $dispatcher->removeListener($event, $listener);
                }
            }
            $dispatcher->addListener($event, [$failing, $method]);
        }

        return $log;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function service(mixed $service, string $class): object
    {
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * Moves the member's lease in the party to the seconds before now, as if their reports had
     * stopped, and makes the party due, so the next tick settles it.
     */
    private function leaseRanOut(string $party, User $member, int $secondsAgo): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement(
            'UPDATE party_participants SET lease_expires_at = clock_timestamp() - make_interval(secs => :seconds) WHERE session_id = :party AND user_id = :user',
            ['seconds' => $secondsAgo, 'party' => $this->partyId($party)->toString(), 'user' => $member->getId()->toString()],
        );
        $connection->executeStatement(
            "UPDATE party_sessions SET deadline_at = clock_timestamp() - interval '1 second' WHERE id = :party",
            ['party' => $this->partyId($party)->toString()],
        );
    }

    private function partyId(string $party): Uuid
    {
        return Uuid::fromString((string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM party_sessions WHERE public_id = :publicId', ['publicId' => $party]));
    }

    /**
     * Puts this process in the place of an HTTP worker with open sockets. Called before the
     * first request, so the live rooms are built on these.
     */
    private function liveSockets(): WebSocketConnectionRegistry
    {
        $workers = $this->createStub(ServerWorkers::class);
        $workers->method('currentHttpWorkerId')->willReturn(0);
        self::getContainer()->set(ServerWorkers::class, $workers);
        $server = $this->createStub(Server::class);
        $server->method('isEstablished')->willReturn(true);
        $server->method('push')->willReturnCallback(function (int $fd, string $data): bool {
            $this->pushed[] = ['fd' => $fd, 'payload' => json_decode($data, true)];

            return true;
        });
        $pusher = self::getContainer()->get(WebSocketPusher::class);
        self::assertInstanceOf(WebSocketPusher::class, $pusher);
        $pusher->setServer($server);
        $registry = self::getContainer()->get(WebSocketConnectionRegistry::class);
        self::assertInstanceOf(WebSocketConnectionRegistry::class, $registry);

        return $registry;
    }

    /**
     * A party with a socket of its host (1) and of a member (2) in its room and, outside the
     * room, a socket of each of two users who are not members: one who was never invited (3)
     * and one the host revoked after they had joined (4).
     *
     * @return array{WebSocketController, WebSocketConnectionRegistry, string, User, User, array<int, User>} the controller, the registry, the party, its host, the member, and the two other users by socket
     */
    private function partyWithItsRoomAndTwoUsersWhoAreNotMembers(): array
    {
        $registry = $this->liveSockets();
        $controller = self::getContainer()->get(WebSocketController::class);
        self::assertInstanceOf(WebSocketController::class, $controller);

        $host = $this->createTestUser();
        $guest = $this->createTestUser();
        $uninvited = $this->createTestUser();
        $revoked = $this->createTestUser();
        $party = $this->party($host);
        $this->invite($host, $guest, $party);
        $this->invite($host, $revoked, $party);
        foreach ([1 => $host, 2 => $guest, 3 => $uninvited, 4 => $revoked] as $fd => $user) {
            $controller->onOpen($fd, $user->getId()->toString(), 'token-' . $fd, null);
        }
        foreach ([1, 2, 4] as $fd) {
            self::answer($this->partyJoin($controller, $fd, $party), $fd, 'party.joined');
        }
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/party/sessions/' . $party . '/invitations/' . $revoked->getPublicId()->toString(), $host)->getStatusCode());
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($this->room($party)));
        $this->pushed = [];

        return [$controller, $registry, $party, $host, $guest, [3 => $uninvited, 4 => $revoked]];
    }

    /**
     * The socket sends `party.join` for the party.
     *
     * @return list<array{fd: int, payload: mixed}> what the server pushed in answer, to this socket and to the room
     */
    private function partyJoin(WebSocketController $controller, int $fd, string $party): array
    {
        return $this->send($controller, $fd, ['type' => 'party.join', 'sessionId' => $party]);
    }

    /**
     * The socket sends the message.
     *
     * @param array<string, mixed> $message
     *
     * @return list<array{fd: int, payload: mixed}> what the server pushed in answer, to this socket and to others
     */
    private function send(WebSocketController $controller, int $fd, array $message): array
    {
        $this->pushed = [];
        $controller->onMessage($fd, json_encode($message, JSON_THROW_ON_ERROR));

        return $this->pushed;
    }

    /** The live room of the party. */
    private function room(string $party): string
    {
        return WebSocketRooms::party($this->partyId($party)->toString());
    }

    /** @return array<string, mixed> */
    private function session(string $party, User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/party/sessions/' . $party, $member), 200, 'data')['data'];
    }

    /** The party the host creates for a video in a new library the host has access to. */
    private function party(User $host, int $maxMembers = 10): string
    {
        $library = $this->library();
        $video = $this->video($library);
        self::getContainer()->get(LibraryAccessPortInterface::class)->grant($host->getId(), $library->getId());

        return $this->createParty($host, $video, $maxMembers);
    }
}

final class PartyLiveRoomLog extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> */
    public array $records = [];

    /** @param mixed[] $context */
    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}

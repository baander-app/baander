<?php

declare(strict_types=1);

namespace App\Tests\Functional\Party;

use App\Auth\Domain\Model\User;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Domain\Event\PartySessionEnded;
use App\Party\Domain\Event\PartyTimelineChanged;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Infrastructure\EventListener\LivePartyRoomListener;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Control\ServerWorkers;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Infrastructure\Swoole\WebSocketRooms;
use App\Shared\Interface\Controller\WebSocketController;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Swoole\WebSocket\Server;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Leaving, ending and each change of the party timeline reach the live room listener, which
 * does nothing outside the web server's HTTP workers, so the routes and commands still
 * complete here. The revoke test and the socket tests put this process in the place of an
 * HTTP worker with open sockets, so the listener changes the room they fill and the party
 * messages run through the application's own controller, bus and handlers.
 */
final class PartyLiveRoomWiringTest extends TestCase
{
    use PartyFixtures;

    private const array ANSWER_FOR_AN_UNKNOWN_PARTY = ['type' => 'error', 'message' => 'Invalid public identity'];

    /** @var list<array{fd: int, payload: mixed}> what the server pushed to its sockets */
    private array $pushed = [];

    public function testTheListenerHearsALeaveAnEndAndATimelineChange(): void
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        $listeners = [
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

    public function testARevokeTakesTheUsersSocketOutOfTheRoomAndTellsTheSocketsThatRemain(): void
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
        self::assertSame([], $this->pushed);

        self::assertSame(204, $this->authenticatedRequest('DELETE', $invitations . $guest->getPublicId()->toString(), $host)->getStatusCode());

        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame([[
            'fd' => 1,
            'payload' => [
                'type' => 'party.member_event',
                'sessionId' => $party,
                'action' => 'leave',
                'userId' => $guest->getPublicId()->toString(),
            ],
        ]], $this->pushed);
    }

    public function testPartyJoinOverTheSocketAdmitsOnlyAMemberOrAnInvitedUserAndHidesThePartyFromEveryoneElse(): void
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
            $controller->onOpen($fd, $user->getId()->toString(), 'token-' . $fd);
        }

        // A user who is neither a member nor invited gets the frame an unknown party gets.
        self::assertSame([['fd' => 3, 'payload' => self::ANSWER_FOR_AN_UNKNOWN_PARTY]], $this->partyJoin($controller, 3, (new PublicId())->toString()));
        self::assertSame([['fd' => 3, 'payload' => self::ANSWER_FOR_AN_UNKNOWN_PARTY]], $this->partyJoin($controller, 3, $party));
        self::assertSame([], $registry->getRoomMembers($room));

        self::assertSame(
            ['fd' => 1, 'payload' => ['type' => 'party.joined', 'sessionId' => $party, 'role' => 'host']],
            $this->partyJoin($controller, 1, $party)[0],
        );
        self::assertSame([1], $registry->getRoomMembers($room));

        $told = ['type' => 'party.member_event', 'sessionId' => $party, 'action' => 'join', 'userId' => $guest->getPublicId()->toString(), 'role' => 'member'];
        $frames = $this->partyJoin($controller, 2, $party);
        // The host's socket in the room hears the party change; the joiner is told it joined, and
        // gets the party's state, before both hear who joined.
        self::assertSame([[1, 'party.playback_state'], [2, 'party.joined'], [2, 'party.state'], [1, 'party.member_event'], [2, 'party.member_event']], self::kinds($frames));
        self::assertSame(['type' => 'party.joined', 'sessionId' => $party, 'role' => 'member'], $frames[1]['payload']);
        self::assertSame($party, $frames[2]['payload']['party']['publicId']);
        self::assertSame($told, $frames[3]['payload']);
        self::assertSame($told, $frames[4]['payload']);
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertEqualsCanonicalizing(
            [$host->getPublicId()->toString(), $guest->getPublicId()->toString()],
            array_column($this->session($party, $host)['members'], 'userId'),
        );

        // A revoked member is out of the room and is answered as the uninvited user was.
        self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/party/sessions/' . $party . '/invitations/' . $guest->getPublicId()->toString(), $host)->getStatusCode());
        self::assertSame([1], $registry->getRoomMembers($room));
        self::assertSame([['fd' => 2, 'payload' => self::ANSWER_FOR_AN_UNKNOWN_PARTY]], $this->partyJoin($controller, 2, $party));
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
            $controller->onOpen($fd, $user->getId()->toString(), 'token-' . $fd);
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
        $controller->onOpen(1, $host->getId()->toString(), 'token-1');
        $controller->onOpen(2, $guest->getId()->toString(), 'token-2');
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
        $started = self::answer($this->command($controller, 1, $party, 'start'), 1, 'party.state');
        self::assertSame('item_start', $started['party']['stateDeadlineKind']);
        $item = $started['party']['currentItem']['publicId'];
        $loaded = $this->send($controller, 1, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        self::assertSame('playing', self::answer($loaded, 1, 'party.state')['party']['playbackState']);
        self::assertSame('paused', self::answer($this->command($controller, 1, $party, 'pause'), 1, 'party.state')['party']['playbackState']);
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
        $controller->onOpen(4, $late->getId()->toString(), 'token-4');
        self::assertSame([['fd' => 4, 'payload' => self::refusal(PartyRefusal::Full, 'party_full')]], $this->partyJoin($controller, 4, $party));
        self::assertSame([], $registry->getRoomMembers($this->room($party)));
        self::assertEqualsCanonicalizing($members, array_column($this->session($party, $host)['members'], 'userId'), 'Nobody left the party.');
        // A member already holds a place, so they still get back in.
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/party/sessions/' . $party . '/join', $second), 200);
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
            self::assertSame([['fd' => $fd, 'payload' => ['type' => 'error', 'message' => $answer]]], $missing);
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

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'error', 'message' => $answer]]], $missing);
        self::assertSame($missing, $real);
        self::assertEqualsCanonicalizing([1, 2], $registry->getRoomMembers($room));
        self::assertSame($stored, $this->stored($party, $host));
    }

    public function testAHostsCommandsOverTheSocketSteerThePartyAndAMembersPauseStepsThemOut(): void
    {
        [$controller, , $party, $host, $guest] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();

        // A member without control who pauses plays on their own; the party is not paused.
        $frames = $this->command($controller, 2, $party, 'pause');
        $state = self::answer($frames, 2, 'party.state');
        self::assertSame('stopped', $state['party']['playbackState']);
        self::assertSame('stepped_out', array_column($state['party']['members'], 'state', 'userId')[$guest->getPublicId()->toString()]);
        self::assertSame([[1, 'party.playback_state'], [2, 'party.playback_state'], [2, 'party.state']], self::kinds($frames), 'The room hears the change; only the sender gets the state.');

        // The host starts the item; with the member stepped out, the host's player alone is waited for.
        $started = self::answer($this->command($controller, 1, $party, 'start'), 1, 'party.state');
        self::assertSame('item_start', $started['party']['stateDeadlineKind']);
        $item = $started['party']['currentItem']['publicId'];
        $loaded = $this->send($controller, 1, ['type' => 'party.report', 'sessionId' => $party, 'deviceId' => 'host-tv', 'itemId' => $item, 'health' => 'in_sync', 'loaded' => true]);
        self::assertSame('playing', self::answer($loaded, 1, 'party.state')['party']['playbackState']);

        $frames = $this->send($controller, 1, ['type' => 'party.command', 'sessionId' => $party, 'requestId' => Uuid::v4()->toString(), 'action' => 'seek', 'position' => 12]);
        foreach ([1, 2] as $fd) {
            $broadcast = self::answer($frames, $fd, 'party.playback_state');
            self::assertSame('playing', $broadcast['playbackState']);
            self::assertEquals(12.0, $broadcast['wallClockPosition'], 'The room hears the stored anchor.');
        }
        $seek = self::answer($frames, 1, 'party.state');
        self::assertEquals(12.0, $seek['party']['anchorPosition']);
        self::assertSame($seek['revision'], $seek['party']['revision']);

        $paused = self::answer($this->command($controller, 1, $party, 'pause'), 1, 'party.state')['party'];
        self::assertSame('paused', $paused['playbackState']);
        // The pause anchors the timeline where it had run to since the seek, which the test reaches within a second.
        self::assertGreaterThanOrEqual(12.0, $paused['anchorPosition']);
        self::assertLessThan(13.0, $paused['anchorPosition']);
        self::assertSame('paused', $this->session($party, $host)['playbackState']);
    }

    public function testAClockSampleOverTheSocketIsOnTheClockOfThePartysAnchor(): void
    {
        [$controller, , $party] = $this->partyWithItsRoomAndTwoUsersWhoAreNotMembers();
        $anchored = self::answer($this->command($controller, 1, $party, 'start'), 1, 'party.state')['party']['anchorAt'];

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
        $controller->onOpen(5, $second->getId()->toString(), 'token-5');
        self::answer($this->send($controller, 5, ['type' => 'party.join', 'sessionId' => $party]), 5, 'party.joined');
        $left = static fn (User $user): array => ['type' => 'party.member_event', 'sessionId' => $party, 'action' => 'leave', 'userId' => $user->getPublicId()->toString()];

        // The leaver is told nothing; the sockets left in the room hear that they left, and that the party changed.
        $frames = $this->send($controller, 2, ['type' => 'party.leave', 'sessionId' => $party]);
        self::assertSame($left($guest), self::answer($frames, 1, 'party.member_event'));
        self::assertSame($left($guest), self::answer($frames, 5, 'party.member_event'));
        self::assertEqualsCanonicalizing([[1, 'party.member_event'], [1, 'party.playback_state'], [5, 'party.member_event'], [5, 'party.playback_state']], self::kinds($frames));
        self::assertEqualsCanonicalizing([1, 5], $registry->getRoomMembers($room));
        self::assertEqualsCanonicalizing(
            [$host->getPublicId()->toString(), $second->getPublicId()->toString()],
            array_column($this->session($party, $host)['members'], 'userId'),
        );

        $frames = $this->send($controller, 1, ['type' => 'party.leave', 'sessionId' => $party]);
        self::assertSame(['fd' => 5, 'payload' => $left($host)], $frames[0]);
        self::assertSame([[5, 'party.member_event'], [5, 'party.playback_state']], self::kinds($frames));
        self::assertSame([5], $registry->getRoomMembers($room));
        $session = $this->session($party, $second);
        self::assertSame($second->getPublicId()->toString(), $session['hostUserId']);
        self::assertSame([$second->getPublicId()->toString()], array_column($session['members'], 'userId'));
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
            $controller->onOpen($fd, $user->getId()->toString(), 'token-' . $fd);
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
        return WebSocketRooms::party((string) $this->entityManager->getConnection()->fetchOne('SELECT id FROM party_sessions WHERE public_id = :publicId', ['publicId' => $party]));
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

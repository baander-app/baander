<?php

declare(strict_types=1);

/*
 * Child process of WebSocketTurnsTest: a Swoole server with the production upgrade handler and WebSocket
 * controller, whose lookups wait as a database query does that lets the worker go on. Two clients connect
 * from a coroutine of the same worker: a companion, whose opening needs a lookup too, and a member. The
 * member sends more frames behind a slow one than may wait, then closes behind two slow ones. Then the server
 * ends a session behind two slow frames, an opening fails, and somebody closes in the middle of an upgrade.
 * Prints as JSON the types of the frames that each received, in order; the refusal and what was handled
 * behind it; how many sockets stay registered; how many of the frames before each close were handled; the
 * code that closed the failed opening; and which pieces of work a connection took that may keep one waiting.
 */

use App\Session\Application\Port\CompanionAssociationInterface;
use App\Shared\Application\LiveUpdates\LiveSubscriptions;
use App\Shared\Application\Port\DiscMenuPushInterface;
use App\Shared\Application\Port\ListeningSessionInteractionInterface;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Application\Port\WebSocketIdentityLookupInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\ConnectionTurns;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Interface\Controller\WebSocketController;
use Swoole\Coroutine;
use Swoole\Coroutine\Client as TcpClient;
use Swoole\Coroutine\Http\Client;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\WebSocket\CloseFrame;
use Swoole\WebSocket\Frame;
use Swoole\WebSocket\Server;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\CoWrapper;
use SwooleBundle\SwooleBundle\Bridge\Symfony\Container\ServicePool\ServicePoolContainer;
use SwooleBundle\SwooleBundle\Server\Configurator\WithWebSocketHandler;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const LOOKUP_SECONDS = 0.1;
/** Longer than the second in which a socket may send 30 frames. */
const SLOWEST_LOOKUP_SECONDS = 1.5;
const SLOWEST_PARTY = 'sssssssssssssssssssss';
const ORIGIN = 'https://baander.app';
const COMPANION_TICKET = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const BROKEN_TICKET = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';
const SLOW_TICKET = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';
const MEMBER_TICKET = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/** The controller's ports: a companion's channel and a party are looked up slowly, and nothing is found. */
final class SlowLookups implements CompanionAssociationInterface, DiscMenuPushInterface, ListeningSessionInteractionInterface, LiveSubscriptions, PartySocketInterface, WebSocketIdentityLookupInterface
{
    public int $partiesAsked = 0;

    public function __construct(private readonly string $userId)
    {
    }

    public function channelContext(string $companionId): array
    {
        if ($companionId === 'broken') {
            throw new RuntimeException('The lookup failed.');
        }
        Coroutine::sleep(LOOKUP_SECONDS);

        return ['user_id' => $this->userId];
    }

    public function partyIdForMember(PublicId $publicId, Uuid $userId): ?Uuid
    {
        ++$this->partiesAsked;
        Coroutine::sleep($publicId->toString() === SLOWEST_PARTY ? SLOWEST_LOOKUP_SECONDS : LOOKUP_SECONDS);

        return null;
    }

    public function partyId(PublicId $publicId): ?Uuid { return null; }
    public function userPublicId(Uuid $userId): ?PublicId { return null; }
    public function transcodeSessionId(PublicId $publicId, Uuid $ownerId): ?Uuid { return null; }
    public function createPairingCode(Uuid $owner): never { self::isNotAsked(); }
    public function register(string $code, string $name): never { self::isNotAsked(); }
    public function channelTicket(string $companionId, #[SensitiveParameter] string $credential, string $origin): never { self::isNotAsked(); }
    public function list(Uuid $owner): never { self::isNotAsked(); }
    public function revoke(Uuid $owner, string $companionId): never { self::isNotAsked(); }
    public function revokeOnDevice(Uuid $owner, Uuid $deviceId): never { self::isNotAsked(); }
    public function authorize(string $companionId, #[SensitiveParameter] string $credential): never { self::isNotAsked(); }
    public function authorizeDestination(string $companionId, #[SensitiveParameter] string $credential, string $destinationPublicId): never { self::isNotAsked(); }
    public function endpointInput(string $companionId, array $input): never { self::isNotAsked(); }
    public function watch(int $connectionId, Uuid $ownerId, string $sessionId, string $clientId): never { self::isNotAsked(); }
    public function unwatch(int $connectionId, ?string $sessionId = null): void {}
    public function coordinate(Uuid $userId, string $operation, array $input, ?string $endpointCapability = null): never { self::isNotAsked(); }
    public function bindPlayback(int $connectionId, Uuid $userId, ?string $incarnationId = null, ?string $endpointCapability = null): never { self::isNotAsked(); }
    public function disconnectPlayback(int $connectionId): void {}
    public function subscribe(int $fd, Uuid $principal, bool $administration): never { self::isNotAsked(); }
    public function unsubscribe(int $fd): void {}
    public function validate(string $type, array $payload): void {}
    public function run(Uuid $userId, Uuid $sessionId, string $type, array $payload): never { self::isNotAsked(); }
    public function state(Uuid $sessionId): never { self::isNotAsked(); }
    public function time(): never { self::isNotAsked(); }

    private static function isNotAsked(): never
    {
        throw new LogicException('The frames of this process do not ask for this.');
    }
}

$userId = Uuid::generate()->toString();
$lookups = new SlowLookups($userId);
$registry = WebSocketConnectionRegistry::create(64, 256);
$pusher = new WebSocketPusher($registry, new JsonEncoder());
$controller = new WebSocketController($registry, $pusher, new MessageBus(), new JsonEncoder(), $lookups, $lookups, $lookups, $lookups, $lookups, companions: $lookups);
$identity = static function (Request $request) use ($userId): array {
    if ($request->get['ticket'] === SLOW_TICKET) {
        Coroutine::sleep(LOOKUP_SECONDS);
    }

    return [
        'user_id' => $userId,
        'access_token_id' => match ($request->get['ticket']) {
            COMPANION_TICKET => 'companion:trial',
            BROKEN_TICKET => 'companion:broken',
            default => 'member-token',
        },
        'scopes' => null,
    ];
};

$server = new Server('127.0.0.1', 0, SWOOLE_PROCESS);
$server->set(['worker_num' => 1, 'enable_coroutine' => true, 'log_level' => SWOOLE_LOG_WARNING]);
new WithWebSocketHandler($controller, new CoWrapper(new ServicePoolContainer([]), new Swoole()), $identity, static fn (): array => [ORIGIN])->configure($server);
$server->on('Request', static fn (Request $request, Response $response) => $response->end());

$connect = static function (string $ticket) use ($server): Client {
    $client = new Client('127.0.0.1', $server->port);
    $client->set(['timeout' => 5, 'open_websocket_close_frame' => true]);
    $client->setHeaders(['Origin' => ORIGIN]);
    if (!$client->upgrade('/api/ws?ticket=' . $ticket)) {
        throw new RuntimeException('The upgrade was answered with ' . $client->statusCode);
    }

    return $client;
};
/** @return list<string> the types of the next frames */
$types = static function (Client $client, int $frames): array {
    $types = [];
    while (count($types) < $frames) {
        $frame = $client->recv(5);
        $types[] = $frame instanceof Frame ? json_decode($frame->data, true)['type'] : 'nothing';
    }

    return $types;
};
$slow = json_encode(['type' => 'party.leave', 'sessionId' => str_repeat('p', 21)], JSON_THROW_ON_ERROR);
$quick = json_encode(['type' => 'ping'], JSON_THROW_ON_ERROR);

$server->on('WorkerStart', static function (Server $server) use ($pusher, $registry, $lookups, $userId, $connect, $types, $slow, $quick): void {
    $pusher->setServer($server);
    $registry->setWorkerId($server->worker_id);
    $registered = static fn (): int => count($registry->getUserConnectionFds($userId));
    Coroutine::create(static function () use ($server, $pusher, $registered, $lookups, $userId, $connect, $types, $slow, $quick): void {
        $result = [];
        $companion = $connect(COMPANION_TICKET);
        $member = $connect(MEMBER_TICKET);
        // The companion's opening still waits for its lookup.
        $companion->push($slow);
        $companion->push($quick);
        $startedAt = microtime(true);
        $member->push($quick);
        $result['member'] = $types($member, 2);
        $result['memberWaited'] = microtime(true) - $startedAt > LOOKUP_SECONDS / 2;
        $result['companion'] = $types($companion, 3);

        // One frame is handled and 32 wait; the next one is refused and named.
        Coroutine::sleep(1.1);
        $member->push(json_encode(['type' => 'party.leave', 'sessionId' => SLOWEST_PARTY], JSON_THROW_ON_ERROR));
        for ($i = 0; $i < 29; ++$i) {
            $member->push($quick);
        }
        Coroutine::sleep(1.1);
        for ($i = 0; $i < 3; ++$i) {
            $member->push($quick);
        }
        $member->push(json_encode(['type' => 'party.step', 'requestId' => $userId], JSON_THROW_ON_ERROR));
        $refusal = $member->recv(5);
        $result['refusal'] = $refusal instanceof Frame ? json_decode($refusal->data, true) : null;
        $result['handledBehindIt'] = array_count_values($types($member, 33));

        $companion->close();
        Coroutine::sleep(LOOKUP_SECONDS / 2);
        $before = $lookups->partiesAsked;
        $member->push($slow);
        $member->push($slow);
        $member->close();
        Coroutine::sleep(LOOKUP_SECONDS / 2);
        $result['registeredAfterTheClose'] = $registered();
        Coroutine::sleep(LOOKUP_SECONDS * 2);
        $result['handledBeforeTheClose'] = $lookups->partiesAsked - $before;

        $ended = $connect(MEMBER_TICKET);
        $types($ended, 1);
        $before = $lookups->partiesAsked;
        $ended->push($slow);
        $ended->push($slow);
        Coroutine::sleep(LOOKUP_SECONDS / 2);
        $pusher->disconnectUser($userId, SWOOLE_WEBSOCKET_CLOSE_POLICY_ERROR, 'The session has ended');
        Coroutine::sleep(LOOKUP_SECONDS * 3);
        $result['handledOfAnEndedSession'] = $lookups->partiesAsked - $before;
        $ended->close();

        $unopened = $connect(BROKEN_TICKET);
        $close = $unopened->recv(1);
        $result['closeOfAFailedOpening'] = $close instanceof CloseFrame ? $close->code : null;
        $unopened->close();

        $hasty = new TcpClient(SWOOLE_SOCK_TCP);
        $hasty->connect('127.0.0.1', $server->port);
        $hasty->send('GET /api/ws?ticket=' . SLOW_TICKET . " HTTP/1.1\r\nHost: 127.0.0.1\r\nOrigin: " . ORIGIN . "\r\nUpgrade: websocket\r\n"
            . "Connection: Upgrade\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n");
        Coroutine::sleep(LOOKUP_SECONDS / 2);
        $hasty->close();
        Coroutine::sleep(LOOKUP_SECONDS * 2);
        $result['registeredAfterAClosedUpgrade'] = $registered();

        $turns = new ConnectionTurns();
        foreach (['handled', 'waiting', 'beyond the bound'] as $piece) {
            Coroutine::create(static function () use ($turns, $piece, &$result): void {
                $result['taken'][$piece] = $turns->run(1, static fn () => Coroutine::sleep(0.01), bound: 1);
            });
        }
        Coroutine::sleep(0.1);
        ksort($result['taken']);
        echo json_encode($result, JSON_THROW_ON_ERROR);
        $server->shutdown();
    });
});
$server->start();

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Controller;

use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Command\StartPlaybackCommand;
use App\Party\Application\Command\SyncPlaybackCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\EventListener\LivePartyRoomListener;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\LiveUpdates\LiveSubscriptions;
use App\Shared\Application\Port\DiscMenuPushInterface;
use App\Shared\Application\Port\ListeningSessionInteractionInterface;
use App\Shared\Application\Port\WebSocketIdentityLookupInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Messenger\ResultStampMiddleware;
use App\Shared\Infrastructure\Messenger\Stamp\PartyMemberResultStamp;
use App\Shared\Infrastructure\Swoole\Control\ServerWorkers;
use App\Shared\Infrastructure\Swoole\SwooleLivePartyRooms;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Infrastructure\Swoole\WebSocketRooms;
use App\Shared\Interface\Controller\WebSocketController;
use App\Transcode\Application\Command\UpdateTranscodePositionCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Swoole\Table;
use Swoole\WebSocket\Server;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

final class WebSocketControllerTest extends TestCase
{
    private WebSocketConnectionRegistry $registry;
    private WebSocketPusher $pusher;
    private Server&Stub $server;
    private MessageBusInterface&Stub $bus;
    private WebSocketController $controller;
    private PartySessionPortInterface&Stub $parties;
    private WebSocketIdentityLookupInterface&Stub $identities;
    private ListeningSessionInteractionInterface&Stub $listeningSessions;

    /** @var list<array{fd: int, data: string}> Captured push calls from the mock server. */
    private array $pushedMessages = [];

    /** @var list<array{fd: int, code: int, reason: string}> Captured close frames from the mock server. */
    private array $closedConnections = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is not loaded.');
        }

        $this->registry = WebSocketConnectionRegistry::create(
            maxConnections: 64,
            maxRoomMembers: 256,
        );

        $this->pushedMessages = [];
        $this->closedConnections = [];
        $this->server = $this->createStub(Server::class);
        $this->server->worker_id = 0;

        $pushedMessages = &$this->pushedMessages;
        $this->server->method('isEstablished')->willReturn(true);
        $this->server->method('push')->willReturnCallback(
            function (int $fd, string $data) use (&$pushedMessages): bool {
                $pushedMessages[] = ['fd' => $fd, 'data' => $data];

                return true;
            },
        );

        $closedConnections = &$this->closedConnections;
        $this->server->method('disconnect')->willReturnCallback(
            function (int $fd, int $code, string $reason) use (&$closedConnections): bool {
                $closedConnections[] = ['fd' => $fd, 'code' => $code, 'reason' => $reason];

                return true;
            },
        );

        $this->pusher = new WebSocketPusher($this->registry, new JsonEncoder());
        $this->pusher->setServer($this->server);

        $this->bus = $this->createStub(MessageBusInterface::class);
        $this->listeningSessions = $this->createStub(ListeningSessionInteractionInterface::class);

        $this->parties = $this->createStub(PartySessionPortInterface::class);
        $this->parties->method('findByPublicId')->willReturnCallback(static fn(PublicId $id): SyncedPartySession => self::party('01900000-0000-7000-8000-00000000000' . substr($id->toString(), -1)));
        $this->parties->method('findByUuid')->willReturnCallback(static fn(Uuid $id): SyncedPartySession => self::party($id->toString()));
        $this->identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        $this->identities->method('partyId')->willReturnCallback(static fn(PublicId $id): Uuid => Uuid::fromString('01900000-0000-7000-8000-00000000000' . substr($id->toString(), -1)));
        // Every user is a live participant in every party, unless a test says otherwise.
        $this->identities->method('partyIdForMember')->willReturnCallback(static fn(PublicId $id): Uuid => Uuid::fromString('01900000-0000-7000-8000-00000000000' . substr($id->toString(), -1)));
        $this->identities->method('userPublicId')->willReturnCallback(static fn(Uuid $id): PublicId => new PublicId(self::publicId($id->toString())));

        $this->controller = new WebSocketController(
            $this->registry,
            $this->pusher,
            $this->bus,
            new JsonEncoder(),
            $this->listeningSessions,
            $this->identities,
            $this->createStub(LiveSubscriptions::class),
            $this->createStub(DiscMenuPushInterface::class),
        );
    }

    public function testLiveSubscriptionUsesTheAuthenticatedPrincipalAndClosesItsObservation(): void
    {
        $principal = Uuid::v7();
        $subscriptions = $this->createMock(LiveSubscriptions::class);
        $subscriptions->expects(self::once())->method('subscribe')->with(7, self::callback(static fn(Uuid $id): bool => $id->toString() === $principal->toString()));
        $subscriptions->expects(self::once())->method('unsubscribe')->with(7);
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $subscriptions, $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(7, $principal->toString(), 'token-7');
        $controller->onMessage(7, '{"type":"live.subscribe","version":1}');
        $controller->onClose(7);
    }

    public function testLiveSubscriptionRejectsClientSelectedAudiencesAndUnknownVersions(): void
    {
        $subscriptions = $this->createMock(LiveSubscriptions::class);
        $subscriptions->expects(self::never())->method('subscribe');
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $subscriptions, $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(7, Uuid::v7()->toString(), 'token-7');
        $controller->onMessage(7, '{"type":"live.subscribe","version":1,"families":["admin-users"]}');
        $controller->onMessage(7, '{"type":"live.subscribe","version":2}');
        self::assertSame('Invalid live subscription', json_decode($this->pushedMessages[1]['data'], true)['message']);
        self::assertSame('Invalid live subscription', json_decode($this->pushedMessages[2]['data'], true)['message']);
    }

    #[DataProvider('transcodePositionCommands')]
    public function testTranscodePositionPreservesFencesAndRetryIdentity(string $action, ?int $generation, ?int $revision): void
    {
        $owner = Uuid::generate();
        $session = Uuid::generate();
        $requestId = Uuid::generate()->toString();
        $this->identities->method('transcodeSessionId')->willReturnCallback(static function (PublicId $id, Uuid $user) use ($owner, $session): Uuid {
            self::assertSame(str_repeat('s', 21), $id->toString());
            self::assertTrue($user->equals($owner));

            return $session;
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))->method('dispatch')->willReturnCallback(
            static function (UpdateTranscodePositionCommand $command) use ($session, $requestId, $action, $generation, $revision): Envelope {
                self::assertTrue($command->sessionId->equals($session));
                self::assertSame(12.5, $command->position);
                self::assertSame($action, $command->action);
                self::assertSame($generation, $command->expectedGeneration);
                self::assertSame($revision, $command->expectedRevision);
                self::assertSame($requestId, $command->requestId);

                // Successful handling can intentionally ignore a stale fence.
                return new Envelope($command);
            },
        );
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, $owner->toString(), 'token-1');
        $payload = ['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5, 'action' => $action, 'requestId' => $requestId];
        if ($generation !== null) {
            $payload['generation'] = $generation;
        }
        if ($revision !== null) {
            $payload['revision'] = $revision;
        }
        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $controller->onMessage(1, json_encode($payload, JSON_THROW_ON_ERROR));
            self::assertSame([
                'type' => 'transcode.position_ack', 'sessionId' => str_repeat('s', 21),
                'position' => 12.5, 'status' => 'processed', 'requestId' => $requestId,
            ], $this->lastPushedPayload());
        }
    }

    /** @return iterable<string, array{string, ?int, ?int}> */
    public static function transcodePositionCommands(): iterable
    {
        yield 'explicit current seek' => ['seek', null, null];
        yield 'native seek' => ['seek', 3, null];
        yield 'stale native seek' => ['seek', 1, null];
        yield 'current progress' => ['progress', 3, 5];
        yield 'stale progress' => ['progress', 1, 2];
        yield 'pause' => ['pause', null, null];
        yield 'resume' => ['resume', null, null];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidTranscodePositions')]
    public function testTranscodePositionRejectsMalformedFieldsBeforeDispatch(array $fields): void
    {
        $this->identities->method('transcodeSessionId')->willReturn(Uuid::generate());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1');
        $message = array_replace(['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5], $fields);
        $controller->onMessage(1, json_encode($message, JSON_THROW_ON_ERROR));
        self::assertSame('error', $this->lastPushedPayload()['type']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidTranscodePositions(): iterable
    {
        foreach ([null, -1, '12', [], true] as $index => $position) {
            yield 'position ' . $index => [['position' => $position]];
        }
        yield 'action' => [['action' => 'delete']];
        foreach ([null, 0, -1, '3', 3.5, true, []] as $index => $fence) {
            yield 'seek generation ' . $index => [['generation' => $fence]];
            yield 'progress generation ' . $index => [['action' => 'progress', 'generation' => $fence, 'revision' => 5]];
            yield 'progress revision ' . $index => [['action' => 'progress', 'generation' => 3, 'revision' => $fence]];
        }
        yield 'progress requires fences' => [['action' => 'progress']];
        foreach ([null, '', 'invalid', 3, []] as $index => $requestId) {
            yield 'request identity ' . $index => [['requestId' => $requestId]];
        }
    }

    public function testTranscodePositionDispatchFailureDoesNotAcknowledgeAndSocketRemainsResponsive(): void
    {
        $this->identities->method('transcodeSessionId')->willReturn(Uuid::generate());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException('Dispatch failed'));
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1');
        $controller->onMessage(1, json_encode(['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5], JSON_THROW_ON_ERROR));
        $this->assertLastPushMatches(1, 'error', ['message' => 'Failed to update transcode position']);
        $controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    public function testTranscodePositionCannotDispatchForAnUnownedSession(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1');
        $controller->onMessage(1, json_encode(['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5], JSON_THROW_ON_ERROR));
        self::assertSame('error', $this->lastPushedPayload()['type']);
    }

    public function testIdentityReadOutageRefusesMutationAndKeepsTheSocketResponsive(): void
    {
        foreach (['party.join', 'party.leave', 'party.playback', 'party.sync', 'transcode.position'] as $type) {
            $this->pushedMessages = [];
            $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
            $identities->method('partyId')->willThrowException(new \RuntimeException('Database unavailable'));
            $identities->method('partyIdForMember')->willThrowException(new \RuntimeException('Database unavailable'));
            $identities->method('transcodeSessionId')->willThrowException(new \RuntimeException('Database unavailable'));
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::never())->method('dispatch');
            $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
            $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
            $controller->onMessage(1, json_encode(['type' => $type, 'sessionId' => str_repeat('s', 21), 'action' => 'play'], JSON_THROW_ON_ERROR));
            $this->assertLastPushMatches(1, 'error', ['message' => 'Identity lookup unavailable']);
            $controller->onMessage(1, '{"type":"ping"}');
            $this->assertLastPushMatches(1, 'pong');
            $payloads = array_column($this->allPushedPayloads(), 'payload');
            self::assertSame(['connected', 'error', 'pong'], array_column($payloads, 'type'));
            $controller->onClose(1);
        }
    }

    public function testJoiningPartyRefusesMissingOrUnavailablePublicUserIdentityBeforeDispatch(): void
    {
        foreach ([false, true] as $unavailable) {
            $this->pushedMessages = [];
            $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
            $identities->method('partyId')->willReturn(new Uuid());
            if ($unavailable) {
                $identities->method('userPublicId')->willThrowException(new \RuntimeException('Database unavailable'));
            } else {
                $identities->method('userPublicId')->willReturn(null);
            }
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::never())->method('dispatch');
            $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
            $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
            $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => str_repeat('s', 21)], JSON_THROW_ON_ERROR));
            self::assertSame([
                ['fd' => 1, 'payload' => ['type' => 'connected']],
                ['fd' => 1, 'payload' => ['type' => 'error', 'message' => 'Identity lookup unavailable']],
            ], $this->allPushedPayloads());
            $controller->onClose(1);
        }
    }

    private static function publicId(string $uuid): string
    {
        return str_repeat('s', 20) . substr($uuid, -1);
    }

    private static function party(string $uuid): SyncedPartySession
    {
        return SyncedPartySession::reconstitute(new SyncedPartySessionState(
            id: Uuid::fromString($uuid),
            publicId: new PublicId(self::publicId($uuid)),
            kind: PartyKind::WatchParty,
            hostUserId: new Uuid(),
            maxMembers: 10,
        ));
    }

    /** @param callable(JoinPartySessionCommand): PartyMembership $handler */
    private function controllerWithJoinHandler(callable $handler, MiddlewareInterface ...$middleware): WebSocketController
    {
        $bus = new MessageBus([...$middleware, new HandleMessageMiddleware(new HandlersLocator([
            JoinPartySessionCommand::class => [$handler],
        ]))]);

        return new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
    }

    /** @return array<string, mixed>|null */
    private function lastPushedPayload(): ?array
    {
        $last = end($this->pushedMessages);
        if ($last === false) {
            return null;
        }

        return json_decode($last['data'], true);
    }

    /**
     * @phpstan-impure
     * @return list<array{fd: int, payload: array<string, mixed>}>
     */
    private function allPushedPayloads(): array
    {
        return array_map(fn(array $m): array => [
            'fd' => $m['fd'],
            'payload' => json_decode($m['data'], true),
        ], $this->pushedMessages);
    }

    /** @param array<string, mixed> $extra */
    private function assertLastPushMatches(int $fd, string $type, array $extra = []): void
    {
        $payload = $this->lastPushedPayload();
        $this->assertNotNull($payload, 'No message was pushed.');
        $lastMessage = end($this->pushedMessages);
        $this->assertSame($fd, $lastMessage['fd']);
        $this->assertSame($type, $payload['type']);
        foreach ($extra as $key => $value) {
            $this->assertSame($value, $payload[$key], "Payload field '{$key}' mismatch.");
        }
    }













    // --- onOpen ---

    public function testLegacyPlaybackMessagesCannotBypassAcknowledgedCoordination(): void
    {
        $this->listeningSessions = $this->createMock(ListeningSessionInteractionInterface::class);
        $this->listeningSessions->expects(self::never())->method('coordinate');
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, new Uuid()->toString(), 'token');
        foreach (['session.join', 'session.playback', 'session.sync'] as $type) {
            $controller->onMessage(1, json_encode(['type' => $type, 'deviceId' => new Uuid()->toString(), 'action' => 'play'], JSON_THROW_ON_ERROR));
            self::assertSame(['type' => 'error', 'message' => 'Unknown message type: "' . $type . '"'], $this->lastPushedPayload());
        }
    }

    public function testOnOpenStoresConnectionInRegistry(): void
    {
        $this->controller->onOpen(1, 'user-uuid-1', 'token-1');

        $conn = $this->registry->getConnection(1);
        $this->assertNotNull($conn);
        $this->assertSame('user-uuid-1', $conn['user_id']);
        $this->assertSame('token-1', $conn['access_token_id']);
        $this->assertSame(0, $conn['worker_id']);
        $this->assertSame([1], $this->registry->getConnectionFdsForAccessTokens(['token-1']));
    }

    public function testOnOpenStoresConnectionWithCorrectWorkerId(): void
    {
        $this->registry->setWorkerId(1);

        $controller = new WebSocketController(
            $this->registry,
            $this->pusher,
            $this->bus,
            new JsonEncoder(),
            $this->listeningSessions,
            $this->identities,
            $this->createStub(LiveSubscriptions::class),
            $this->createStub(DiscMenuPushInterface::class),
        );

        $controller->onOpen(5, 'user-uuid-2', 'token-5');

        $conn = $this->registry->getConnection(5);
        $this->assertNotNull($conn);
        $this->assertSame(1, $conn['worker_id']);
    }

    public function testOnOpenSendsAConnectedMessageWithoutAReconnectToken(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'connected']]], $this->allPushedPayloads());
    }

    public function testPlaybackAcknowledgementsUseOnlyTheRegisteredConnectionAuthority(): void
    {
        $owner = Uuid::v7()->toString();
        $incarnation = Uuid::v7()->toString();
        $otherIncarnation = Uuid::v7()->toString();
        $recording = new class {
            /** @var list<array{string, string, mixed, ?string}> */
            public array $calls = [];
        };
        $this->listeningSessions->method('coordinate')->willReturnCallback(
            static function (Uuid $actor, string $operation, array $input, ?string $capability) use ($recording, $incarnation): array {
                $recording->calls[] = [$actor->toString(), $operation, $input['incarnationId'] ?? null, $capability];

                return $operation === 'endpoint'
                    ? ['endpoint' => ['incarnationId' => $incarnation, 'capability' => 'private-endpoint-capability']]
                    : ['schemaVersion' => 1, 'commands' => []];
            },
        );
        $this->controller->onOpen(1, $owner, 'token-1');
        $this->controller->onOpen(2, $owner, 'token-2');
        $this->pushedMessages = [];

        $this->controller->onMessage(2, json_encode(['type' => 'session.ack', 'incarnationId' => $incarnation], JSON_THROW_ON_ERROR));
        self::assertCount(0, $recording->calls);
        self::assertSame('session.error', $this->allPushedPayloads()[0]['payload']['type']);

        $this->controller->onMessage(1, json_encode(['type' => 'session.endpoint', 'userId' => Uuid::v7()->toString()], JSON_THROW_ON_ERROR));
        $this->controller->onMessage(1, json_encode(['type' => 'session.ack', 'incarnationId' => $otherIncarnation], JSON_THROW_ON_ERROR));
        self::assertCount(1, $recording->calls);

        $this->controller->onMessage(1, json_encode(['type' => 'session.ack'], JSON_THROW_ON_ERROR));
        self::assertSame([$owner, 'ack', $incarnation, 'private-endpoint-capability'], $recording->calls[1]);
        foreach ($this->allPushedPayloads() as $message) {
            if ($message['fd'] === 2) {
                self::assertArrayNotHasKey('data', $message['payload']);
            }
        }

        $this->controller->onClose(1);
        $this->controller->onOpen(1, $owner, 'new-token');
        $this->controller->onMessage(1, json_encode(['type' => 'session.ack', 'incarnationId' => $incarnation], JSON_THROW_ON_ERROR));
        self::assertCount(2, $recording->calls);
        $messages = $this->allPushedPayloads();
        self::assertSame('session.error', $messages[array_key_last($messages)]['payload']['type']);
    }

    public function testPlaybackRegistrationCannotPublishAuthorityToAReusedConnection(): void
    {
        $owner = Uuid::v7()->toString();
        $replacement = Uuid::v7()->toString();
        $incarnation = Uuid::v7()->toString();
        $this->listeningSessions->method('coordinate')->willReturnCallback(
            function () use ($replacement, $incarnation): array {
                $this->controller->onClose(1);
                $this->controller->onOpen(1, $replacement, 'replacement-token');

                return ['endpoint' => ['incarnationId' => $incarnation, 'capability' => 'old-private-capability']];
            },
        );
        $this->controller->onOpen(1, $owner, 'original-token');
        $this->pushedMessages = [];
        $this->controller->onMessage(1, json_encode(['type' => 'session.endpoint'], JSON_THROW_ON_ERROR));

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'connected']]], $this->allPushedPayloads());
        $this->controller->onMessage(1, json_encode(['type' => 'session.ack', 'incarnationId' => $incarnation], JSON_THROW_ON_ERROR));
        self::assertSame('session.error', $this->allPushedPayloads()[1]['payload']['type']);
    }

    // --- onMessage ---

    public function testOnMessageWithPingSendsPong(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode(['type' => 'ping']));

        // First push is connected, second is pong
        $all = $this->allPushedPayloads();
        $this->assertCount(2, $all);
        $this->assertSame('connected', $all[0]['payload']['type']);
        $this->assertSame('pong', $all[1]['payload']['type']);
    }

    public function testOnMessageWithInvalidJsonSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, 'not-json{{{');

        $payload = $this->lastPushedPayload();
        $this->assertNotNull($payload);
        $this->assertSame('error', $payload['type']);
        $this->assertSame('Invalid JSON', $payload['message']);
    }

    public function testOnMessageWithMissingTypeSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode(['data' => 'hello']));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Invalid message format: must be JSON with a "type" field']);
    }

    public function testOnMessageWithUnknownTypeSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode(['type' => 'bogus.type']));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Unknown message type: "bogus.type"']);
    }

    public function testOnMessageWithEmptyStringSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, '');

        $payload = $this->lastPushedPayload();
        $this->assertNotNull($payload);
        $this->assertSame('error', $payload['type']);
    }

    public function testOnMessageWithoutOpenSendsAuthError(): void
    {
        // No onOpen called — userId not tracked
        $this->controller->onMessage(1, json_encode(['type' => 'ping']));

        $payload = $this->lastPushedPayload();
        $this->assertNotNull($payload);
        $this->assertSame('error', $payload['type']);
        $this->assertSame('Not authenticated', $payload['message']);
    }

    // --- Room join/leave ---

    public function testRoomJoinOfAnUnknownRoomIsRefusedAndLogged(): void
    {
        $logger = new RefusalRecordingLogger();
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $logger);
        $controller->onOpen(1, 'user-1', 'token-1');

        $controller->onMessage(1, json_encode(['type' => 'room.join', 'room' => 'notifications:user-1'], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Unknown room']);
        self::assertSame([], $this->registry->getRoomMembers('notifications:user-1'));
        self::assertSame([['WebSocket room join refused', 'notifications:user-1']], $logger->warnings);
    }

    /** A party room carries the party's broadcasts, so only party.join, which checks membership, adds a connection to it. */
    public function testRoomJoinOfAPartyRoomIsRefusedSoANonMemberGetsNoPartyBroadcasts(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000009', 'token-1');

        $this->controller->onMessage(1, json_encode(['type' => 'room.join', 'room' => 'party:' . $sessionId], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Party rooms are joined with party.join']);
        self::assertSame([], $this->registry->getRoomMembers('party:' . $sessionId));
        $this->pushedMessages = [];
        $this->pusher->broadcast('party:' . $sessionId, ['type' => 'party.member_event']);
        self::assertSame([], $this->pushedMessages);
    }

    public function testRoomJoinWithoutRoomFieldSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode(['type' => 'room.join']));

        $this->assertLastPushMatches(1, 'error', ['message' => 'room.join requires a non-empty "room" field']);
    }

    public function testRoomLeaveRemovesMembership(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');
        $this->registry->joinRoom('party:01900000-0000-7000-8000-000000000002', 1);

        $this->controller->onMessage(1, json_encode([
            'type' => 'room.leave',
            'room' => 'party:01900000-0000-7000-8000-000000000002',
        ]));

        $this->assertSame([], $this->registry->getRoomMembers('party:01900000-0000-7000-8000-000000000002'));
        $this->assertLastPushMatches(1, 'room.left', ['room' => 'party:01900000-0000-7000-8000-000000000002']);
    }

    public function testRoomLeaveNotJoinedDoesNotCrash(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode([
            'type' => 'room.leave',
            'room' => 'nonexistent',
        ]));

        $this->assertLastPushMatches(1, 'room.left', ['room' => 'nonexistent']);
    }

    // --- Party messages ---

    public function testPartyJoinWithoutSessionIdSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode(['type' => 'party.join']));

        $this->assertLastPushMatches(1, 'error', ['message' => 'party.join requires a "sessionId" field']);
    }

    public function testPartyJoinWithInvalidUuidSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        $this->controller->onMessage(1, json_encode([
            'type' => 'party.join',
            'sessionId' => 'not-a-uuid',
        ]));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Invalid public identity']);
    }

    /** @return iterable<string, array{MemberRole, string}> */
    public static function joinedRoles(): iterable
    {
        yield 'host' => [MemberRole::Host, 'host'];
        yield 'member' => [MemberRole::Member, 'member'];
    }

    #[DataProvider('joinedRoles')]
    public function testPartyJoinReportsTheRoleOfTheJoinedMember(MemberRole $role, string $reported): void
    {
        $userId = '01900000-0000-7000-8000-000000000001';
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $controller = $this->controllerWithJoinHandler(static fn(JoinPartySessionCommand $command): PartyMembership => new PartyMembership(
            PartyParticipant::join($command->getUserId(), $command->getSessionId()),
            $role,
        ), new ResultStampMiddleware([PartyMemberResultStamp::class]));
        $controller->onOpen(1, $userId, 'token-1');

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([1], $this->registry->getRoomMembers('party:' . $sessionId));
        self::assertContains(['fd' => 1, 'payload' => ['type' => 'party.joined', 'sessionId' => self::publicId($sessionId), 'role' => $reported]], $this->allPushedPayloads());
    }

    public function testPartyJoinWithoutAStampedResultSendsErrorAndKeepsConnectionUsable(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        // Without ResultStampMiddleware the joined member never reaches the controller.
        $controller = $this->controllerWithJoinHandler(static fn(JoinPartySessionCommand $command): PartyMembership => new PartyMembership(
            PartyParticipant::join($command->getUserId(), $command->getSessionId()),
            MemberRole::Member,
        ));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Failed to join party session']);
        self::assertSame([], $this->registry->getRoomMembers('party:' . $sessionId));
        $controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    public function testPartyJoinOfAPartyTheHandlerHidesGetsTheFrameOfAnUnknownPartyAndStaysOutOfTheRoom(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        // The party exists; no party has the other public ID.
        $identities->method('partyId')->willReturnCallback(static fn(PublicId $id): ?Uuid => $id->toString() === self::publicId($sessionId) ? Uuid::fromString($sessionId) : null);
        $identities->method('userPublicId')->willReturnCallback(static fn(Uuid $id): PublicId => new PublicId(self::publicId($id->toString())));
        $this->identities = $identities;
        // The handler hides the party from a user who is neither a member of it nor invited to it.
        $controller = $this->controllerWithJoinHandler(
            static fn(JoinPartySessionCommand $command): never => throw new PartyNotFoundException(),
            new ResultStampMiddleware([PartyMemberResultStamp::class]),
        );
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));
        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => str_repeat('u', 21)], JSON_THROW_ON_ERROR));

        [$hidden, $unknown] = $this->allPushedPayloads();
        self::assertSame(['fd' => 1, 'payload' => ['type' => 'error', 'message' => 'Invalid public identity']], $unknown);
        self::assertSame($unknown, $hidden);
        self::assertSame([], $this->registry->getRoomMembers('party:' . $sessionId));
    }

    /** @return iterable<string, array{PartyRefusal, string}> every refusal and the code clients read */
    public static function partyRefusals(): iterable
    {
        yield 'the party has ended' => [PartyRefusal::Ended, 'party_ended'];
        yield 'the party is full' => [PartyRefusal::Full, 'party_full'];
        yield 'the host declined' => [PartyRefusal::Declined, 'party_join_declined'];
        yield 'the host removed the user' => [PartyRefusal::RemovedByHost, 'party_removed_by_host'];
        yield 'an administrator removed the user' => [PartyRefusal::RemovedByAdministrator, 'party_removed_by_administrator'];
        yield 'parties are switched off' => [PartyRefusal::SwitchedOff, 'parties_switched_off'];
        yield 'as many parties as allowed are running' => [PartyRefusal::ConcurrentLimit, 'party_concurrent_limit'];
        yield 'no stream is free' => [PartyRefusal::NoStreamFree, 'party_no_stream_free'];
        yield 'the user may not host' => [PartyRefusal::MayNotHost, 'party_may_not_host'];
    }

    public function testEveryPartyRefusalHasACaseInTheSocketMappingTests(): void
    {
        self::assertSame(
            array_map(static fn(PartyRefusal $refusal): string => $refusal->value, PartyRefusal::cases()),
            array_column(iterator_to_array(self::partyRefusals(), false), 1),
        );
    }

    #[DataProvider('partyRefusals')]
    public function testARefusedPartyJoinCarriesTheRefusalsCodeAndStaysOutOfTheRoom(PartyRefusal $refusal, string $code): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $refused = new PartyRefusedException($refusal);
        $controller = $this->controllerWithJoinHandler(
            static fn(JoinPartySessionCommand $command): never => throw $refused,
            new ResultStampMiddleware([PartyMemberResultStamp::class]),
        );
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame(
            [['fd' => 1, 'payload' => ['type' => 'error', 'message' => $refused->getMessage(), 'reason' => $code]]],
            $this->allPushedPayloads(),
        );
        self::assertSame([], $this->registry->getRoomMembers('party:' . $sessionId));
    }

    /** @return iterable<string, array{array<string, mixed>}> a party message other than join, without the party it names */
    public static function refusedPartyCommands(): iterable
    {
        yield 'leave' => [['type' => 'party.leave']];
        yield 'play' => [['type' => 'party.playback', 'action' => 'play', 'position' => 12.5]];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('refusedPartyCommands')]
    public function testARefusalOfAnotherPartyCommandCarriesItsCodeToo(array $message): void
    {
        $refused = new PartyRefusedException(PartyRefusal::RemovedByAdministrator);
        $this->bus->method('dispatch')->willReturnCallback(static function (object $command) use ($refused): never {
            throw new HandlerFailedException(new Envelope($command), ['party.handler' => $refused]);
        });
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $this->pushedMessages = [];

        $this->controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002')], JSON_THROW_ON_ERROR));

        self::assertSame(
            [['fd' => 1, 'payload' => ['type' => 'error', 'message' => $refused->getMessage(), 'reason' => 'party_removed_by_administrator']]],
            $this->allPushedPayloads(),
        );
    }

    public function testAConflictWithoutAReasonCodeIsAPlainRefusal(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $controller = $this->controllerWithJoinHandler(
            static fn(JoinPartySessionCommand $command): never => throw new ConflictException('Another change came first.'),
            new ResultStampMiddleware([PartyMemberResultStamp::class]),
        );
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'error', 'message' => 'Party operation refused']]], $this->allPushedPayloads());
    }

    /** @return iterable<string, array{bool, string}> whether the participation can be read, and what the joiner is told */
    public static function joinersWhoseParticipationIsNotLiveAfterTheJoin(): iterable
    {
        // A revoke that committed between the join and the room entry: answered as for an unknown party.
        yield 'the participation has ended' => [true, 'Invalid public identity'];
        yield 'the participation cannot be read' => [false, 'Identity lookup unavailable'];
    }

    #[DataProvider('joinersWhoseParticipationIsNotLiveAfterTheJoin')]
    public function testPartyJoinLeavesTheRoomAgainUnlessTheParticipationIsStillLiveAfterEnteringIt(bool $readable, string $message): void
    {
        $joiner = '01900000-0000-7000-8000-000000000001';
        $member = '01900000-0000-7000-8000-000000000003';
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $room = WebSocketRooms::party($sessionId);
        $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        $identities->method('partyId')->willReturn(Uuid::fromString($sessionId));
        $identities->method('userPublicId')->willReturnCallback(static fn(Uuid $id): PublicId => new PublicId(self::publicId($id->toString())));
        // Only the joiner's participation in this party is not live: every other user's is.
        $identities->method('partyIdForMember')->willReturnCallback(static function (PublicId $party, Uuid $user) use ($sessionId, $joiner, $readable): ?Uuid {
            if ($party->toString() !== self::publicId($sessionId) || $user->toString() !== $joiner) {
                return Uuid::fromString($sessionId);
            }

            return $readable ? null : throw new \RuntimeException('Database unavailable');
        });
        $this->identities = $identities;
        // The handler admits the joiner and commits the participation.
        $controller = $this->controllerWithJoinHandler(static fn(JoinPartySessionCommand $command): PartyMembership => new PartyMembership(
            PartyParticipant::join($command->getUserId(), $command->getSessionId()),
            MemberRole::Member,
        ), new ResultStampMiddleware([PartyMemberResultStamp::class]));
        $controller->onOpen(1, $joiner, 'token-1');
        $controller->onOpen(2, $member, 'token-2');
        $this->registry->joinRoom($room, 2);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([2], $this->registry->getRoomMembers($room));
        // The joiner is told once and not that it joined, and the member in the room hears nothing.
        self::assertSame([['fd' => 1, 'payload' => ['type' => 'error', 'message' => $message]]], $this->allPushedPayloads());
        $controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function failedPartyCommands(): iterable
    {
        yield 'join' => ['party.join', null];
        yield 'leave' => ['party.leave', null];
        yield 'play' => ['party.playback', 'play'];
        yield 'pause' => ['party.playback', 'pause'];
        yield 'seek' => ['party.playback', 'seek'];
    }

    #[DataProvider('failedPartyCommands')]
    public function testPartyHandlerFailureSendsErrorAndKeepsConnectionUsable(string $type, ?string $action): void
    {
        $userId = '01900000-0000-7000-8000-000000000001';
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $this->bus->method('dispatch')->willReturnCallback(
            static function (object $command): never {
                throw new HandlerFailedException(new Envelope($command), [
                    'party.handler' => new \RuntimeException('Party operation refused'),
                ]);
            },
        );
        $this->controller->onOpen(1, $userId, 'token-1');
        $messageCount = count($this->pushedMessages);

        $this->controller->onMessage(1, json_encode([
            'type' => $type,
            'sessionId' => self::publicId($sessionId),
            'action' => $action,
            'position' => 12.5,
        ], JSON_THROW_ON_ERROR));

        $this->assertCount($messageCount + 1, $this->pushedMessages);
        $this->assertLastPushMatches(1, 'error', ['message' => 'Party operation refused']);
        $this->controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    public function testPartySyncUsesAuthenticatedUserAndReturnsTheHandledPosition(): void
    {
        $userId = '01900000-0000-7000-8000-000000000001';
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $received = null;
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SyncPlaybackCommand::class => [static function (SyncPlaybackCommand $command) use (&$received): float {
                $received = $command;

                return 43.25;
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, $userId, 'token-1');

        $controller->onMessage(1, json_encode([
            'type' => 'party.sync',
            'sessionId' => self::publicId($sessionId),
            'userId' => '01900000-0000-7000-8000-000000000003',
            'position' => 42,
            'latency' => 0.25,
        ], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(SyncPlaybackCommand::class, $received);
        self::assertSame($userId, $received->getUserId()->toString());
        self::assertSame($sessionId, $received->getSessionId()->toString());
        self::assertSame(42.0, $received->getClientPosition());
        self::assertSame(0.25, $received->getClientLatency());
        $this->assertLastPushMatches(1, 'party.sync_response', ['serverPosition' => 43.25]);
    }

    /** @return iterable<string, array{mixed, mixed}> */
    public static function invalidPartySyncNumbers(): iterable
    {
        yield 'negative position' => [-1, 0];
        yield 'text position' => ['42', 0];
        yield 'array position' => [[], 0];
        yield 'boolean position' => [true, 0];
        yield 'null position' => [null, 0];
        yield 'null latency' => [0, null];
        yield 'negative latency' => [0, -1];
        yield 'excessive latency' => [0, 10.01];
        yield 'text latency' => [0, 'fast'];
    }

    #[DataProvider('invalidPartySyncNumbers')]
    public function testPartySyncRejectsInvalidNumbersBeforeDispatch(mixed $position, mixed $latency): void
    {
        $this->bus->method('dispatch')->willReturnCallback(static function (): never {
            self::fail('Invalid sync input must not reach the message bus.');
        });
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');

        $this->controller->onMessage(1, json_encode([
            'type' => 'party.sync',
            'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002'),
            'position' => $position,
            'latency' => $latency,
        ], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Invalid position or latency']);
    }

    public function testPartySyncWithoutHandledResultFailsClosed(): void
    {
        $this->bus->method('dispatch')->willReturnCallback(static fn(object $command): Envelope => new Envelope($command));
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');

        $this->controller->onMessage(1, json_encode([
            'type' => 'party.sync',
            'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002'),
        ], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Sync failed']);
    }

    public function testPartySyncRejectsOverflowingJsonNumber(): void
    {
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');

        $this->controller->onMessage(1, '{"type":"party.sync","sessionId":"ssssssssssssssssssss2","position":1e999}');

        $this->assertLastPushMatches(1, 'error', ['message' => 'Invalid position or latency']);
    }

    public function testPartySyncHandlerDenialDoesNotExposeSessionData(): void
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SyncPlaybackCommand::class => [static function (): never {
                throw new AccessDeniedException('Private party');
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $messageCount = count($this->pushedMessages);

        $controller->onMessage(1, '{"type":"party.sync","sessionId":"ssssssssssssssssssss2"}');

        self::assertCount($messageCount + 1, $this->pushedMessages);
        self::assertSame(['type' => 'error', 'message' => 'Sync failed'], $this->lastPushedPayload());
        $controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the message without the party it names, and what an unknown party answers */
    public static function messagesToAPartyTheSenderIsNotAMemberOf(): iterable
    {
        yield 'leave' => [['type' => 'party.leave'], 'Invalid public identity'];
        yield 'play' => [['type' => 'party.playback', 'action' => 'play', 'position' => 12.5], 'Invalid sessionId or action'];
        yield 'pause' => [['type' => 'party.playback', 'action' => 'pause'], 'Invalid sessionId or action'];
        yield 'seek' => [['type' => 'party.playback', 'action' => 'seek', 'position' => 12.5], 'Invalid sessionId or action'];
        yield 'sync' => [['type' => 'party.sync', 'position' => 12.5, 'latency' => 0.25], 'Invalid sessionId format'];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('messagesToAPartyTheSenderIsNotAMemberOf')]
    public function testAPartyMessageFromAUserWhoIsNotAMemberGetsTheFrameOfAnUnknownPartyAndChangesNothing(array $message, string $answer): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $room = WebSocketRooms::party($sessionId);
        $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        // The party exists, but the sender is no live participant in it; no party has the other public ID.
        $identities->method('partyId')->willReturnCallback(static fn(PublicId $id): ?Uuid => $id->toString() === self::publicId($sessionId) ? Uuid::fromString($sessionId) : null);
        $identities->method('partyIdForMember')->willReturn(null);
        $this->bus->method('dispatch')->willReturnCallback(static function (): never {
            self::fail('A message from a user who is not a member must not reach the message bus.');
        });
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $controller->onOpen(2, '01900000-0000-7000-8000-000000000003', 'token-2');
        $this->registry->joinRoom($room, 2);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));
        $controller->onMessage(1, json_encode([...$message, 'sessionId' => str_repeat('u', 21)], JSON_THROW_ON_ERROR));

        // One frame each, to the sender alone: the member in the party's room hears nothing.
        self::assertSame([
            ['fd' => 1, 'payload' => ['type' => 'error', 'message' => $answer]],
            ['fd' => 1, 'payload' => ['type' => 'error', 'message' => $answer]],
        ], $this->allPushedPayloads());
        self::assertSame([2], $this->registry->getRoomMembers($room));
    }

    public function testAPlayWithANullPositionIsDispatchedLikeAPlayWithoutOne(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        $identities->method('partyIdForMember')->willReturn(Uuid::fromString($sessionId));
        $positions = [];
        $this->bus->method('dispatch')->willReturnCallback(static function (object $command) use (&$positions): Envelope {
            self::assertInstanceOf(StartPlaybackCommand::class, $command);
            $positions[] = $command->getPosition();

            return new Envelope($command);
        });
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $this->pushedMessages = [];

        foreach ([['position' => null], []] as $position) {
            $controller->onMessage(1, json_encode(['type' => 'party.playback', 'action' => 'play', 'sessionId' => self::publicId($sessionId), ...$position], JSON_THROW_ON_ERROR));
        }

        self::assertSame([null, null], $positions);
        self::assertSame([], $this->allPushedPayloads());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the malformed message without the party it names, and what its sender is told */
    public static function malformedPartyMessages(): iterable
    {
        yield 'playback with an unknown action' => [['type' => 'party.playback', 'action' => 'rewind'], 'Invalid sessionId or action'];
        // Joining and leaving have messages of their own; playback acts on neither.
        yield 'playback with join as the action' => [['type' => 'party.playback', 'action' => 'join'], 'Invalid sessionId or action'];
        yield 'playback with leave as the action' => [['type' => 'party.playback', 'action' => 'leave'], 'Invalid sessionId or action'];
        yield 'playback without an action' => [['type' => 'party.playback'], 'Invalid sessionId or action'];
        yield 'playback with an action that is not text' => [['type' => 'party.playback', 'action' => ['play']], 'Invalid sessionId or action'];
        yield 'playback with a text position' => [['type' => 'party.playback', 'action' => 'seek', 'position' => '12.5'], 'Invalid sessionId or action'];
        yield 'pause with a text position' => [['type' => 'party.playback', 'action' => 'pause', 'position' => 'now'], 'Invalid sessionId or action'];
        yield 'sync with a text position' => [['type' => 'party.sync', 'position' => '42'], 'Invalid position or latency'];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('malformedPartyMessages')]
    public function testAMalformedPartyMessageGetsTheSameAnswerWhetherOrNotThePartyExists(array $message, string $answer): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $room = WebSocketRooms::party($sessionId);
        $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        // The sender is a member of the party; no party has the other public ID.
        $party = static fn(PublicId $id): ?Uuid => $id->toString() === self::publicId($sessionId) ? Uuid::fromString($sessionId) : null;
        $identities->method('partyId')->willReturnCallback($party);
        $identities->method('partyIdForMember')->willReturnCallback($party);
        $this->bus->method('dispatch')->willReturnCallback(static function (): never {
            self::fail('A malformed message must not reach the message bus.');
        });
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        $controller->onOpen(2, '01900000-0000-7000-8000-000000000003', 'token-2');
        $this->registry->joinRoom($room, 1);
        $this->registry->joinRoom($room, 2);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));
        $controller->onMessage(1, json_encode([...$message, 'sessionId' => str_repeat('u', 21)], JSON_THROW_ON_ERROR));

        self::assertSame([
            ['fd' => 1, 'payload' => ['type' => 'error', 'message' => $answer]],
            ['fd' => 1, 'payload' => ['type' => 'error', 'message' => $answer]],
        ], $this->allPushedPayloads());
    }

    // --- Rate limiting ---

    public function testRateLimitTriggersAfterMaxMessagesPerSecond(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        for ($i = 0; $i < 30; ++$i) {
            $this->controller->onMessage(1, json_encode(['type' => 'ping']));
        }

        $all = $this->allPushedPayloads();
        $pongCount = array_filter($all, fn(array $m): bool => $m['payload']['type'] === 'pong');
        $this->assertCount(30, $pongCount);

        $this->controller->onMessage(1, json_encode(['type' => 'ping']));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Rate limit exceeded']);
        // 1 (connected) + 30 (pong) + 1 (rate limit error) = 32
        $this->assertCount(32, $this->pushedMessages);
    }

    public function testFramesOverTheRateLimitAreRefusedBeforeTheyAreDecoded(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        for ($i = 0; $i < 31; ++$i) {
            $this->controller->onMessage(1, '{not json');
        }

        $messages = array_column(array_column($this->allPushedPayloads(), 'payload'), 'message');
        self::assertCount(30, array_keys($messages, 'Invalid JSON', true));
        $this->assertLastPushMatches(1, 'error', ['message' => 'Rate limit exceeded']);
    }

    public function testSustainedTrafficOverTheRateLimitClosesTheSocketWithPolicyViolation(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');

        for ($i = 0; $i < 299; ++$i) {
            $this->controller->onMessage(1, json_encode(['type' => 'ping']));
        }
        self::assertSame([], $this->closedConnections);

        $this->controller->onMessage(1, json_encode(['type' => 'ping']));
        $this->controller->onMessage(1, json_encode(['type' => 'ping']));

        self::assertSame([['fd' => 1, 'code' => 1008, 'reason' => 'Message rate limit exceeded']], $this->closedConnections);
    }

    public function testAFrameOverTheSizeCapClosesTheSocketWithMessageTooBigBeforeDecoding(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');
        $pushedBefore = count($this->pushedMessages);

        $this->controller->onMessage(1, json_encode(['type' => 'ping', 'padding' => str_repeat('a', 65536)]));

        self::assertSame([['fd' => 1, 'code' => 1009, 'reason' => 'Message too big']], $this->closedConnections);
        self::assertCount($pushedBefore, $this->pushedMessages, 'An oversized frame gets no answer.');
    }

    public function testAFrameAtTheSizeCapIsHandled(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');
        $frame = json_encode(['type' => 'ping', 'padding' => '']);
        $frame = json_encode(['type' => 'ping', 'padding' => str_repeat('a', 65536 - strlen($frame))]);

        $this->controller->onMessage(1, $frame);

        self::assertSame(65536, strlen($frame));
        self::assertSame([], $this->closedConnections);
        $this->assertLastPushMatches(1, 'pong');
    }

    // --- onClose ---

    public function testOnCloseRemovesConnectionFromRegistry(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');
        $this->assertNotNull($this->registry->getConnection(1));

        $this->controller->onClose(1);

        $this->assertConnectionMissing(1);
    }

    public function testOnCloseDoesNotThrowForUnknownFd(): void
    {
        $this->controller->onClose(999);
        $this->assertNull($this->registry->getConnection(999));
    }

    public function testOnCloseCleansUpRoomMemberships(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');
        $this->registry->joinRoom('room:123', 1);

        $this->assertSame([1], $this->registry->getRoomMembers('room:123'));

        $this->controller->onClose(1);

        $this->assertConnectionMissing(1);
        $this->assertSame([], $this->registry->getRoomMembers('room:123'));
    }

    // --- Identity ---

    public function testAuthReconnectIsAnUnknownMessageAndTheConnectionKeepsItsIdentity(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1');
        $this->registry->addConnection(2, 'user-2', 0, 'token-2');

        $this->controller->onMessage(1, json_encode([
            'type' => 'auth.reconnect',
            'reconnectToken' => 'a-token-of-user-2',
        ], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Unknown message type: "auth.reconnect"']);
        self::assertSame('user-1', $this->registry->getConnection(1)['user_id'] ?? null);
        self::assertSame([1], $this->registry->getUserConnectionFds('user-1'));
    }

    // --- Party leave ---

    public function testPartyLeaveTakesEverySocketOfTheUserOutOfTheRoomAndTellsTheOthersOnce(): void
    {
        $leaver = '01900000-0000-7000-8000-000000000001';
        $member = '01900000-0000-7000-8000-000000000002';
        $sessionId = '01900000-0000-7000-8000-00000000000a';
        $room = WebSocketRooms::party($sessionId);
        // The Leave handler dispatches MemberLeft; the Party listener changes the room.
        $workers = $this->createStub(ServerWorkers::class);
        $workers->method('currentHttpWorkerId')->willReturn(0);
        $partyIdentities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $partyIdentities->method('userPublicId')->willReturnCallback(static fn(Uuid $id): PublicId => new PublicId(self::publicId($id->toString())));
        $listener = new LivePartyRoomListener(new SwooleLivePartyRooms($workers, $this->registry, $this->pusher), $this->parties, $partyIdentities);
        $events = new EventDispatcher();
        $events->addListener(MemberLeft::class, $listener->onMemberLeft(...));
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            LeavePartySessionCommand::class => [static function (LeavePartySessionCommand $command) use ($events): void {
                $events->dispatch(new MemberLeft($command->getSessionId(), $command->getUserId()));
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class));
        $controller->onOpen(1, $leaver, 'token-1');
        $controller->onOpen(2, $leaver, 'token-2');
        $controller->onOpen(3, $member, 'token-3');
        foreach ([1, 2, 3] as $fd) {
            $this->registry->joinRoom($room, $fd);
        }
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.leave', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([3], $this->registry->getRoomMembers($room));
        self::assertSame([[
            'fd' => 3,
            'payload' => ['type' => 'party.member_event', 'sessionId' => self::publicId($sessionId), 'action' => 'leave', 'userId' => self::publicId($leaver)],
        ]], $this->allPushedPayloads());
    }

    // --- Registrations the registry refuses ---

    public function testOnOpenOverTheUserLimitClosesTheConnectionWithoutRegisteringIt(): void
    {
        for ($fd = 1; $fd <= 10; ++$fd) {
            $this->controller->onOpen($fd, 'user-1', 'token-' . $fd);
        }
        $this->pushedMessages = [];

        $this->controller->onOpen(11, 'user-1', 'token-11');

        self::assertSame([['fd' => 11, 'code' => 1008, 'reason' => 'Too many connections for this user']], $this->closedConnections);
        self::assertSame([], $this->pushedMessages, 'A refused connection was told it is connected.');
        $this->assertConnectionMissing(11);
        $this->controller->onMessage(11, '{"type":"ping"}');
        $this->assertLastPushMatches(11, 'error', ['message' => 'Not authenticated']);
    }

    public function testOnOpenWhenTheConnectionTableIsFullClosesTheConnectionWithoutRegisteringIt(): void
    {
        self::fillTable($this->registryTable('connections'), ['user_id' => 'filler', 'worker_id' => 0, 'connected_at' => 0]);

        $this->controller->onOpen(1, 'user-1', 'token-1');

        self::assertSame([['fd' => 1, 'code' => 1013, 'reason' => 'Server connection limit reached']], $this->closedConnections);
        self::assertSame([], $this->pushedMessages);
        $this->assertConnectionMissing(1);
    }

    public function testPartyJoinTheRegistryRefusesSendsAnErrorInsteadOfJoined(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $controller = $this->controllerWithJoinHandler(static fn(JoinPartySessionCommand $command): PartyMembership => new PartyMembership(
            PartyParticipant::join($command->getUserId(), $command->getSessionId()),
            MemberRole::Member,
        ), new ResultStampMiddleware([PartyMemberResultStamp::class]));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1');
        self::fillTable($this->registryTable('roomMembers'), ['joined_at' => 0]);

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Room limit reached; try again later']);
        self::assertSame([], $this->registry->getRoomMembers('party:' . $sessionId));
        foreach ($this->allPushedPayloads() as $push) {
            self::assertNotSame('party.joined', $push['payload']['type']);
        }
    }

    private function registryTable(string $property): Table
    {
        $table = (new \ReflectionProperty($this->registry, $property))->getValue($this->registry);
        self::assertInstanceOf(Table::class, $table);

        return $table;
    }

    /**
     * Writes filler rows until a thousand writes in a row are refused, so no key
     * can still find a free bucket.
     *
     * @param array<string, int|string> $row
     */
    private static function fillTable(Table $table, array $row): void
    {
        $refusedInARow = 0;
        for ($key = 0; $refusedInARow < 1000; ++$key) {
            self::assertLessThan(100_000, $key, 'The table never filled up.');
            $refusedInARow = @$table->set('filler-' . $key, $row) ? 0 : $refusedInARow + 1;
        }
    }

    private function assertConnectionMissing(int $fd): void
    {
        self::assertNull($this->registry->getConnection($fd));
    }

    public function testDiscMenuWatchesReachThePushRelayAndARefusalIsAnswered(): void
    {
        $owner = Uuid::v7();
        $session = Uuid::v7()->toString();
        $player = Uuid::v7()->toString();
        $watched = [];
        $unwatched = [];
        $push = $this->createStub(DiscMenuPushInterface::class);
        $push->method('watch')->willReturnCallback(
            static function (int $fd, Uuid $user, string $id, string $client) use (&$watched, $owner, $session, $player): bool {
                $watched[] = [$fd, $user->toString(), $id, $client];

                return $user->equals($owner) && $id === $session && $client === $player;
            },
        );
        $push->method('unwatch')->willReturnCallback(static function (int $fd, ?string $id = null) use (&$unwatched): void {
            $unwatched[] = [$fd, $id];
        });
        $controller = new WebSocketController(
            $this->registry,
            $this->pusher,
            $this->bus,
            new JsonEncoder(),
            $this->listeningSessions,
            $this->identities,
            $this->createStub(LiveSubscriptions::class),
            $push,
        );
        $controller->onOpen(3, $owner->toString(), 'token-3');
        $this->pushedMessages = [];

        $controller->onMessage(3, json_encode(['type' => 'disc_menu.watch', 'sessionId' => $session, 'requestId' => $player], JSON_THROW_ON_ERROR));
        self::assertSame([], $this->pushedMessages, 'An accepted watch is answered by the relay\'s first push.');
        $controller->onMessage(3, json_encode(['type' => 'disc_menu.watch', 'sessionId' => $session, 'requestId' => Uuid::v7()->toString()], JSON_THROW_ON_ERROR));
        $controller->onMessage(3, json_encode(['type' => 'disc_menu.watch', 'sessionId' => 12, 'requestId' => $player], JSON_THROW_ON_ERROR));
        $controller->onMessage(3, json_encode(['type' => 'disc_menu.unwatch', 'sessionId' => $session], JSON_THROW_ON_ERROR));
        $controller->onClose(3);

        self::assertCount(2, $watched, 'A watch without string identifiers never reaches the relay.');
        self::assertSame([3, $owner->toString(), $session, $player], $watched[0]);
        self::assertSame(
            [['type' => 'disc_menu.watch_refused', 'sessionId' => $session], ['type' => 'disc_menu.watch_refused', 'sessionId' => null]],
            array_map(static fn (array $message): mixed => json_decode($message['data'], true), $this->pushedMessages),
        );
        self::assertSame([[3, $session], [3, null]], $unwatched);
    }
}

final class RefusalRecordingLogger extends AbstractLogger
{
    /** @var list<array{string, mixed}> */
    public array $warnings = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if ($level === LogLevel::WARNING) {
            $this->warnings[] = [(string) $message, $context['room'] ?? null];
        }
    }
}

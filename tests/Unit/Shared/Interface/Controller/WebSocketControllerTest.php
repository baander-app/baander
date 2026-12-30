<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Interface\Controller;

use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Command\ReportPartyPlaybackCommand;
use App\Party\Application\Command\SettlePartyCommand;
use App\Party\Application\Command\SteerPartyCommand;
use App\Party\Application\DTO\PartySessionView;
use App\Party\Application\DTO\PartyTurnResult;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyClockPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Domain\Event\MemberLeft;
use App\Party\Application\DTO\PartyMembership;
use App\Party\Domain\Model\PartyParticipant;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Model\SyncedPartySessionState;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Infrastructure\EventListener\LivePartyRoomListener;
use App\Party\Interface\WebSocket\PartySocketMessages;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\LiveUpdates\LiveSubscriptions;
use App\Shared\Application\Port\DiscMenuPushInterface;
use App\Shared\Application\Port\ListeningSessionInteractionInterface;
use App\Shared\Application\Port\PartySocketInterface;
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
use App\Shared\Interface\WebSocket\WebSocketErrorReason;
use App\Transcode\Application\Command\UpdateTranscodePositionCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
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
            $this->partySocket($this->bus),
        );
    }

    public function testLiveSubscriptionUsesTheAuthenticatedPrincipalAndClosesItsObservation(): void
    {
        $principal = Uuid::v7();
        $subscriptions = $this->createMock(LiveSubscriptions::class);
        $subscriptions->expects(self::once())->method('subscribe')->with(7, self::callback(static fn(Uuid $id): bool => $id->toString() === $principal->toString()), true);
        $subscriptions->expects(self::once())->method('unsubscribe')->with(7);
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $subscriptions, $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(7, $principal->toString(), 'token-7', null);
        $controller->onMessage(7, '{"type":"live.subscribe","version":1}');
        $controller->onClose(7);
    }

    public function testADelegatedConnectionsLiveSubscriptionCarriesNoAdministrationFamilies(): void
    {
        $administrator = Uuid::v7();
        $subscriptions = $this->createMock(LiveSubscriptions::class);
        $subscriptions->expects(self::once())->method('subscribe')->with(8, self::callback(static fn(Uuid $id): bool => $id->toString() === $administrator->toString()), false);
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $subscriptions, $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(8, $administrator->toString(), 'tv-token', ['profile', 'library', 'playlist', 'preferences', 'live']);
        $controller->onMessage(8, '{"type":"live.subscribe","version":1}');
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function partyMessages(): iterable
    {
        yield 'join' => ['party.join', ['sessionId' => str_repeat('p', 20) . '1']];
        yield 'leave' => ['party.leave', ['sessionId' => str_repeat('p', 20) . '1']];
        yield 'command' => ['party.command', ['sessionId' => str_repeat('p', 20) . '1', 'action' => 'pause']];
        yield 'clock sample' => ['party.time', ['clientTime' => 12.5]];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('partyMessages')]
    public function testADelegatedConnectionIsRefusedEveryPartyMessage(string $type, array $fields): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'tv-token', ['profile', 'library', 'playlist', 'preferences', 'live']);
        $requestId = Uuid::v4()->toString();

        $controller->onMessage(1, json_encode(['type' => $type, 'requestId' => $requestId, ...$fields], JSON_THROW_ON_ERROR));

        self::assertSame(
            ['type' => 'error', 'message' => 'The access token does not grant this message.', 'reason' => 'insufficient_scope', 'requestId' => $requestId],
            $this->lastPushedPayload(),
        );
        self::assertCount(2, $this->pushedMessages, 'Only the connected frame and the refusal.');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function libraryMessages(): iterable
    {
        yield 'playback control' => [['type' => 'session.control', 'expectedRevision' => 3, 'action' => 'pause']];
        yield 'playback snapshot' => [['type' => 'session.snapshot']];
        yield 'transcode position' => [['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5]];
        yield 'disc menu watch' => [['type' => 'disc_menu.watch', 'sessionId' => str_repeat('d', 21)]];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('libraryMessages')]
    public function testADelegatedConnectionWithoutTheLibraryScopeIsRefusedPlaybackTranscodeAndDiscMenuMessages(array $message): void
    {
        $sessions = $this->createMock(ListeningSessionInteractionInterface::class);
        $sessions->expects(self::never())->method('coordinate');
        $identities = $this->createMock(WebSocketIdentityLookupInterface::class);
        $identities->expects(self::never())->method('transcodeSessionId');
        $discMenus = $this->createMock(DiscMenuPushInterface::class);
        $discMenus->expects(self::never())->method('watch');
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $sessions, $identities, $this->createStub(LiveSubscriptions::class), $discMenus, $this->partySocket($this->bus));
        $controller->onOpen(1, Uuid::v7()->toString(), 'tv-token', ['live']);
        $requestId = Uuid::v4()->toString();

        $controller->onMessage(1, json_encode([...$message, 'requestId' => $requestId], JSON_THROW_ON_ERROR));

        self::assertSame(
            ['type' => 'error', 'message' => 'The access token does not grant this message.', 'reason' => 'insufficient_scope', 'requestId' => $requestId],
            $this->lastPushedPayload(),
        );
    }

    public function testADelegatedConnectionWithTheLibraryScopeCoordinatesPlayback(): void
    {
        $owner = Uuid::v7();
        $sessions = $this->createMock(ListeningSessionInteractionInterface::class);
        $sessions->expects(self::once())->method('coordinate')
            ->with(self::callback(static fn(Uuid $id): bool => $id->equals($owner)), 'control', self::anything(), null)
            ->willReturn(['revision' => 4]);
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $sessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(1, $owner->toString(), 'tv-token', ['library', 'live']);

        $controller->onMessage(1, json_encode(['type' => 'session.control', 'expectedRevision' => 3, 'action' => 'pause'], JSON_THROW_ON_ERROR));

        self::assertSame(['type' => 'session.snapshot', 'data' => ['revision' => 4]], $this->lastPushedPayload());
    }

    public function testLiveSubscriptionRejectsClientSelectedAudiencesAndUnknownVersions(): void
    {
        $subscriptions = $this->createMock(LiveSubscriptions::class);
        $subscriptions->expects(self::never())->method('subscribe');
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $subscriptions, $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(7, Uuid::v7()->toString(), 'token-7', null);
        $controller->onMessage(7, '{"type":"live.subscribe","version":1,"families":["admin-users"]}');
        $controller->onMessage(7, '{"type":"live.subscribe","version":2}');
        $refused = ['type' => 'error', 'message' => 'Invalid live subscription', 'reason' => 'invalid_message'];
        self::assertSame($refused, json_decode($this->pushedMessages[1]['data'], true));
        self::assertSame($refused, json_decode($this->pushedMessages[2]['data'], true));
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
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, $owner->toString(), 'token-1', null);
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
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1', null);
        $message = array_replace(['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5], $fields);
        $controller->onMessage(1, json_encode($message, JSON_THROW_ON_ERROR));
        $answer = $this->lastPushedPayload();
        self::assertSame('error', $answer['type']);
        self::assertSame('invalid_message', $answer['reason']);
        self::assertArrayNotHasKey('requestId', $answer, 'Only a request ID that is a UUID is echoed.');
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
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1', null);
        $requestId = Uuid::v4()->toString();
        $controller->onMessage(1, json_encode(['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5, 'requestId' => $requestId], JSON_THROW_ON_ERROR));
        self::assertSame(
            ['type' => 'error', 'message' => 'Failed to update transcode position', 'reason' => 'transcode_position_failed', 'requestId' => $requestId],
            $this->lastPushedPayload(),
        );
        $controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    public function testTranscodePositionCannotDispatchForAnUnownedSession(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1', null);
        $requestId = Uuid::v4()->toString();
        $controller->onMessage(1, json_encode(['type' => 'transcode.position', 'sessionId' => str_repeat('s', 21), 'position' => 12.5, 'requestId' => $requestId], JSON_THROW_ON_ERROR));
        self::assertSame(
            ['type' => 'error', 'message' => 'Invalid sessionId format', 'reason' => 'transcode_session_not_found', 'requestId' => $requestId],
            $this->lastPushedPayload(),
        );
    }

    public function testTranscodePositionWithASessionIdThatIsNotAPublicIdIsAnInvalidMessage(): void
    {
        $this->identities->method('transcodeSessionId')->willReturn(Uuid::generate());
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, Uuid::generate()->toString(), 'token-1', null);
        $requestId = Uuid::v4()->toString();
        $controller->onMessage(1, json_encode(['type' => 'transcode.position', 'sessionId' => 'not-a-public-id', 'position' => 12.5, 'requestId' => $requestId], JSON_THROW_ON_ERROR));
        self::assertSame(
            ['type' => 'error', 'message' => 'Invalid sessionId format', 'reason' => 'invalid_message', 'requestId' => $requestId],
            $this->lastPushedPayload(),
        );
    }

    public function testIdentityReadOutageRefusesMutationAndKeepsTheSocketResponsive(): void
    {
        $wellFormed = [
            'party.join' => [],
            'party.leave' => [],
            'party.command' => ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001', 'action' => 'play'],
            'party.step' => ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000002'],
            'party.return' => ['requestId' => '0193b3c4-1d2e-7f00-8a00-000000000003'],
            'party.report' => ['deviceId' => 'phone', 'health' => 'in_sync'],
            'transcode.position' => ['action' => 'play'],
        ];
        foreach ($wellFormed as $type => $fields) {
            $this->pushedMessages = [];
            $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
            $identities->method('partyId')->willThrowException(new \RuntimeException('Database unavailable'));
            $identities->method('partyIdForMember')->willThrowException(new \RuntimeException('Database unavailable'));
            $identities->method('transcodeSessionId')->willThrowException(new \RuntimeException('Database unavailable'));
            $bus = $this->createMock(MessageBusInterface::class);
            $bus->expects(self::never())->method('dispatch');
            $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
            $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
            $controller->onMessage(1, json_encode(['type' => $type, 'sessionId' => str_repeat('s', 21), ...$fields], JSON_THROW_ON_ERROR));
            self::assertSame(
                ['type' => 'error', 'message' => 'Identity lookup unavailable', 'reason' => 'identity_lookup_unavailable', ...self::echoed($fields)],
                $this->lastPushedPayload(),
            );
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
            $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
            $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
            $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => str_repeat('s', 21)], JSON_THROW_ON_ERROR));
            self::assertSame([
                ['fd' => 1, 'payload' => ['type' => 'connected']],
                ['fd' => 1, 'payload' => ['type' => 'error', 'message' => 'Identity lookup unavailable', 'reason' => 'identity_lookup_unavailable']],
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

    /** The instant the party clock reads in these tests. */
    private const string NOW = '2026-12-12T12:00:00.250000+00:00';

    /**
     * The party messages as the Party context answers them, over the given bus: a party state
     * carries the party as its public identity and the party clock present it.
     */
    private function partySocket(MessageBusInterface $bus): PartySocketInterface
    {
        $identities = $this->createStub(PartyPublicIdentityPortInterface::class);
        $identities->method('session')->willReturnCallback(
            static fn(SyncedPartySession $session, \DateTimeImmutable $observedAt, ?array $participants = null): PartySessionView => new PartySessionView($session, null, null, $observedAt),
        );
        $clock = $this->createStub(PartyClockPortInterface::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable(self::NOW));

        return new PartySocketMessages($bus, $identities, $clock);
    }

    /**
     * A turn's answer: the party at the test clock's instant, and the revision a command produced.
     *
     * @return PartyTurnResult<null>
     */
    private static function turn(Uuid $sessionId, ?int $revision = null): PartyTurnResult
    {
        return new PartyTurnResult(self::party($sessionId->toString()), [], new \DateTimeImmutable(self::NOW), null, $revision);
    }

    /** @param callable(JoinPartySessionCommand): PartyMembership $handler */
    private function controllerWithJoinHandler(callable $handler, MiddlewareInterface ...$middleware): WebSocketController
    {
        $bus = new MessageBus([...$middleware, new HandleMessageMiddleware(new HandlersLocator([
            JoinPartySessionCommand::class => [$handler],
            SettlePartyCommand::class => [static fn(SettlePartyCommand $command): PartyTurnResult => self::turn($command->sessionId)],
        ]))]);

        return new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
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

    /**
     * @phpstan-impure
     * @return list<string> the frames as the server sent them
     */
    private function pushedFrames(): array
    {
        return array_column($this->pushedMessages, 'data');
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

    /**
     * What an error answer adds for the message it answers: the message's request ID, when it is a UUID.
     *
     * @param array<string, mixed> $message
     * @return array{requestId?: string}
     */
    private static function echoed(array $message): array
    {
        $requestId = $message['requestId'] ?? null;

        return is_string($requestId) && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $requestId) === 1
            ? ['requestId' => $requestId]
            : [];
    }













    // --- onOpen ---

    public function testLegacyPlaybackMessagesCannotBypassAcknowledgedCoordination(): void
    {
        $this->listeningSessions = $this->createMock(ListeningSessionInteractionInterface::class);
        $this->listeningSessions->expects(self::never())->method('coordinate');
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(1, new Uuid()->toString(), 'token', null);
        foreach (['session.join', 'session.playback', 'session.sync'] as $type) {
            $controller->onMessage(1, json_encode(['type' => $type, 'deviceId' => new Uuid()->toString(), 'action' => 'play'], JSON_THROW_ON_ERROR));
            self::assertSame(['type' => 'error', 'message' => 'Unknown message type: "' . $type . '"', 'reason' => 'unknown_message_type'], $this->lastPushedPayload());
        }
    }

    public function testOnOpenStoresConnectionInRegistry(): void
    {
        $this->controller->onOpen(1, 'user-uuid-1', 'token-1', null);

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
            $this->partySocket($this->bus),
        );

        $controller->onOpen(5, 'user-uuid-2', 'token-5', null);

        $conn = $this->registry->getConnection(5);
        $this->assertNotNull($conn);
        $this->assertSame(1, $conn['worker_id']);
    }

    public function testOnOpenSendsAConnectedMessageWithoutAReconnectToken(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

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
        $this->controller->onOpen(1, $owner, 'token-1', null);
        $this->controller->onOpen(2, $owner, 'token-2', null);
        $this->pushedMessages = [];

        $this->controller->onMessage(2, json_encode(['type' => 'session.ack', 'incarnationId' => $incarnation], JSON_THROW_ON_ERROR));
        self::assertCount(0, $recording->calls);
        self::assertSame(
            ['type' => 'session.error', 'message' => 'Register an endpoint on this connection first.', 'reason' => 'playback_refused'],
            $this->allPushedPayloads()[0]['payload'],
        );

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
        $this->controller->onOpen(1, $owner, 'new-token', null);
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
                $this->controller->onOpen(1, $replacement, 'replacement-token', null);

                return ['endpoint' => ['incarnationId' => $incarnation, 'capability' => 'old-private-capability']];
            },
        );
        $this->controller->onOpen(1, $owner, 'original-token', null);
        $this->pushedMessages = [];
        $this->controller->onMessage(1, json_encode(['type' => 'session.endpoint'], JSON_THROW_ON_ERROR));

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'connected']]], $this->allPushedPayloads());
        $this->controller->onMessage(1, json_encode(['type' => 'session.ack', 'incarnationId' => $incarnation], JSON_THROW_ON_ERROR));
        self::assertSame('session.error', $this->allPushedPayloads()[1]['payload']['type']);
    }

    // --- onMessage ---

    public function testOnMessageWithPingSendsPong(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'ping']));

        // First push is connected, second is pong
        $all = $this->allPushedPayloads();
        $this->assertCount(2, $all);
        $this->assertSame('connected', $all[0]['payload']['type']);
        $this->assertSame('pong', $all[1]['payload']['type']);
    }

    public function testOnMessageWithInvalidJsonSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, 'not-json{{{');
        self::assertSame(['type' => 'error', 'message' => 'Invalid JSON', 'reason' => 'invalid_json'], $this->lastPushedPayload());

        $this->controller->onMessage(1, '{"type":"party.step","requestId":"0193b3c4-1d2e-7f00-8a00-000000000001"');
        self::assertSame(['type' => 'error', 'message' => 'Invalid JSON', 'reason' => 'invalid_json'], $this->lastPushedPayload());
    }

    public function testOnMessageWithMissingTypeSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['data' => 'hello']));
        self::assertSame(
            ['type' => 'error', 'message' => 'Invalid message format: must be JSON with a "type" field', 'reason' => 'invalid_message'],
            $this->lastPushedPayload(),
        );

        $this->controller->onMessage(1, json_encode(['type' => '', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001']));
        self::assertSame(
            ['type' => 'error', 'message' => 'Invalid message format: must be JSON with a "type" field', 'reason' => 'invalid_message', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001'],
            $this->lastPushedPayload(),
        );
    }

    public function testOnMessageWithUnknownTypeSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'bogus.type']));
        self::assertSame(['type' => 'error', 'message' => 'Unknown message type: "bogus.type"', 'reason' => 'unknown_message_type'], $this->lastPushedPayload());

        $this->controller->onMessage(1, json_encode(['type' => 'bogus.type', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001']));
        self::assertSame(
            ['type' => 'error', 'message' => 'Unknown message type: "bogus.type"', 'reason' => 'unknown_message_type', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001'],
            $this->lastPushedPayload(),
        );
    }

    public function testOnMessageWithEmptyStringSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, '');

        self::assertSame(['type' => 'error', 'message' => 'Invalid JSON', 'reason' => 'invalid_json'], $this->lastPushedPayload());
    }

    public function testOnMessageWithoutOpenSendsAuthError(): void
    {
        // No onOpen called — userId not tracked
        $this->controller->onMessage(1, json_encode(['type' => 'ping']));

        self::assertSame(['type' => 'error', 'message' => 'Not authenticated', 'reason' => 'not_authenticated'], $this->lastPushedPayload());
    }

    // --- Room join/leave ---

    public function testRoomJoinOfAnUnknownRoomIsRefusedAndLogged(): void
    {
        $logger = new RefusalRecordingLogger();
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus), $logger);
        $controller->onOpen(1, 'user-1', 'token-1', null);

        $controller->onMessage(1, json_encode(['type' => 'room.join', 'room' => 'notifications:user-1'], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Unknown room', 'reason' => 'unknown_room']);
        self::assertSame([], $this->registry->getRoomMembers('notifications:user-1'));
        self::assertSame([['WebSocket room join refused', 'notifications:user-1']], $logger->warnings);
    }

    /** A party room carries the party's broadcasts, so only party.join, which checks membership, adds a connection to it. */
    public function testRoomJoinOfAPartyRoomIsRefusedSoANonMemberGetsNoPartyBroadcasts(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000009', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'room.join', 'room' => 'party:' . $sessionId], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Party rooms are joined with party.join', 'reason' => 'party_room_requires_party_join']);
        self::assertSame([], $this->registry->getRoomMembers('party:' . $sessionId));
        $this->pushedMessages = [];
        $this->pusher->broadcast('party:' . $sessionId, ['type' => 'party.member_event']);
        self::assertSame([], $this->pushedMessages);
    }

    public function testRoomJoinWithoutRoomFieldSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'room.join']));
        $this->assertLastPushMatches(1, 'error', ['message' => 'room.join requires a non-empty "room" field', 'reason' => 'invalid_message']);

        $this->controller->onMessage(1, json_encode(['type' => 'room.leave']));
        $this->assertLastPushMatches(1, 'error', ['message' => 'room.leave requires a non-empty "room" field', 'reason' => 'invalid_message']);
    }

    public function testRoomLeaveRemovesMembership(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);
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
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode([
            'type' => 'room.leave',
            'room' => 'nonexistent',
        ]));

        $this->assertLastPushMatches(1, 'room.left', ['room' => 'nonexistent']);
    }

    // --- Party messages ---

    public function testPartyJoinWithoutSessionIdSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'party.join']));

        $this->assertLastPushMatches(1, 'error', ['message' => 'party.join requires a "sessionId" field', 'reason' => 'invalid_message']);
    }

    public function testPartyJoinWithInvalidUuidSendsError(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        $this->controller->onMessage(1, json_encode([
            'type' => 'party.join',
            'sessionId' => 'not-a-uuid',
        ]));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Invalid public identity', 'reason' => 'party_not_found']);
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
        $controller->onOpen(1, $userId, 'token-1', null);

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
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Failed to join party session', 'reason' => 'party_join_failed']);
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
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));
        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => str_repeat('u', 21)], JSON_THROW_ON_ERROR));

        [$hidden, $unknown] = $this->allPushedPayloads();
        self::assertSame(['fd' => 1, 'payload' => ['type' => 'error', 'message' => 'Invalid public identity', 'reason' => 'party_not_found']], $unknown);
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
        yield 'the queue is full' => [PartyRefusal::QueueFull, 'party_queue_full'];
        yield 'the user takes part in another party' => [PartyRefusal::InAnotherParty, 'party_in_another_party'];
        yield 'the user holds no invitation' => [PartyRefusal::NotInvited, 'party_not_invited'];
        yield 'an administrator removed the invitee' => [PartyRefusal::InviteeRemovedByAdministrator, 'party_invitee_removed_by_administrator'];
        yield 'a party runs in the room' => [PartyRefusal::RoomBusy, 'party_room_busy'];
        yield 'the party holds as many invitations as it may' => [PartyRefusal::InvitationsFull, 'party_invitations_full'];
        yield 'the invited user has joined' => [PartyRefusal::InviteeJoined, 'party_invitee_joined'];
    }

    /** The reasons the socket's own errors name, as the real-time patterns page documents them. */
    private const array DOCUMENTED_REASONS = [
        'rate_limited',
        'invalid_json',
        'invalid_message',
        'not_authenticated',
        'insufficient_scope',
        'unknown_message_type',
        'unknown_room',
        'party_room_requires_party_join',
        'room_limit_reached',
        'party_not_found',
        'party_operation_refused',
        'party_join_failed',
        'party_leave_failed',
        'party_operation_failed',
        'party_clock_unavailable',
        'identity_lookup_unavailable',
        'transcode_session_not_found',
        'transcode_position_failed',
        'playback_refused',
        'playback_failed',
    ];

    /** A refusal that names its own code passes it through; every other error names one of these. */
    public function testEveryReasonTheSocketNamesIsDocumented(): void
    {
        $reasons = array_column(WebSocketErrorReason::cases(), 'value');
        $refusalCodes = array_column(PartyRefusal::cases(), 'value');

        self::assertSame(self::DOCUMENTED_REASONS, $reasons);
        self::assertSame([], array_intersect($reasons, $refusalCodes));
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
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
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
        yield 'play' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001', 'action' => 'play', 'position' => 12.5]];
        yield 'report' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'in_sync']];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('refusedPartyCommands')]
    public function testARefusalOfAnotherPartyCommandCarriesItsCodeToo(array $message): void
    {
        $refused = new PartyRefusedException(PartyRefusal::RemovedByAdministrator);
        $this->bus->method('dispatch')->willReturnCallback(static function (object $command) use ($refused): never {
            throw new HandlerFailedException(new Envelope($command), ['party.handler' => $refused]);
        });
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $this->pushedMessages = [];

        $this->controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002')], JSON_THROW_ON_ERROR));

        self::assertSame(
            [['fd' => 1, 'payload' => ['type' => 'error', 'message' => $refused->getMessage(), 'reason' => 'party_removed_by_administrator', ...self::echoed($message)]]],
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
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([['fd' => 1, 'payload' => ['type' => 'error', 'message' => 'Party operation refused', 'reason' => 'party_operation_refused']]], $this->allPushedPayloads());
    }

    /** @return iterable<string, array{bool, string, string}> whether the participation can be read, and what the joiner is told and why */
    public static function joinersWhoseParticipationIsNotLiveAfterTheJoin(): iterable
    {
        // A revoke that committed between the join and the room entry: answered as for an unknown party.
        yield 'the participation has ended' => [true, 'Invalid public identity', 'party_not_found'];
        yield 'the participation cannot be read' => [false, 'Identity lookup unavailable', 'identity_lookup_unavailable'];
    }

    #[DataProvider('joinersWhoseParticipationIsNotLiveAfterTheJoin')]
    public function testPartyJoinLeavesTheRoomAgainUnlessTheParticipationIsStillLiveAfterEnteringIt(bool $readable, string $message, string $reason): void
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
        $controller->onOpen(1, $joiner, 'token-1', null);
        $controller->onOpen(2, $member, 'token-2', null);
        $this->registry->joinRoom($room, 2);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([2], $this->registry->getRoomMembers($room));
        // The joiner is told once and not that it joined, and the member in the room hears nothing.
        self::assertSame([['fd' => 1, 'payload' => ['type' => 'error', 'message' => $message, 'reason' => $reason]]], $this->allPushedPayloads());
        $controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    /** @return iterable<string, array{array<string, mixed>}> a party message without the party it names */
    public static function failedPartyCommands(): iterable
    {
        yield 'join' => [['type' => 'party.join']];
        yield 'leave' => [['type' => 'party.leave']];
        yield 'play' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001', 'action' => 'play', 'position' => 12.5]];
        yield 'seek' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000002', 'action' => 'seek', 'position' => 12.5]];
        yield 'step out' => [['type' => 'party.step', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000003']];
        yield 'return' => [['type' => 'party.return', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000004']];
        yield 'report' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'buffering']];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('failedPartyCommands')]
    public function testPartyHandlerFailureSendsErrorAndKeepsConnectionUsable(array $message): void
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
        $this->controller->onOpen(1, $userId, 'token-1', null);
        $messageCount = count($this->pushedMessages);

        $this->controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        $this->assertCount($messageCount + 1, $this->pushedMessages);
        self::assertSame(
            ['type' => 'error', 'message' => 'Party operation refused', 'reason' => 'party_operation_refused', ...self::echoed($message)],
            $this->lastPushedPayload(),
        );
        $this->controller->onMessage(1, '{"type":"ping"}');
        $this->assertLastPushMatches(1, 'pong');
    }

    public function testAPartyCommandRunsAsTheAuthenticatedMemberAndAnswersWithTheRevisionItProduced(): void
    {
        $userId = '01900000-0000-7000-8000-000000000001';
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $requestId = '0193b3c4-1d2e-7f00-8a00-0000000000aa';
        $received = null;
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SteerPartyCommand::class => [static function (SteerPartyCommand $command) use (&$received): PartyTurnResult {
                $received = $command;

                return self::turn($command->sessionId, revision: 7);
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, $userId, 'token-1', null);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode([
            'type' => 'party.command',
            'sessionId' => self::publicId($sessionId),
            // A user ID in the message names nobody: the command is the sender's.
            'userId' => '01900000-0000-7000-8000-000000000003',
            'requestId' => $requestId,
            'action' => 'seek',
            'position' => 42,
        ], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(SteerPartyCommand::class, $received);
        self::assertSame($userId, $received->userId->toString());
        self::assertSame($sessionId, $received->sessionId->toString());
        self::assertSame($requestId, $received->requestId->toString());
        self::assertSame(PartyAction::Seek, $received->action);
        self::assertSame(42.0, $received->position);
        $answer = $this->allPushedPayloads();
        self::assertCount(1, $answer, 'Only the sender is answered.');
        self::assertSame(1, $answer[0]['fd']);
        self::assertSame('party.state', $answer[0]['payload']['type']);
        self::assertSame($requestId, $answer[0]['payload']['requestId']);
        self::assertSame(7, $answer[0]['payload']['revision']);
        self::assertSame($answer[0]['payload']['sessionId'], $answer[0]['payload']['party']['publicId']);
        self::assertSame('2026-12-12T12:00:00.250+00:00', $answer[0]['payload']['party']['serverTime']);
    }

    /** @return iterable<string, array{array<string, mixed>, PartyAction}> */
    public static function stepsOutAndBack(): iterable
    {
        yield 'step out' => [['type' => 'party.step'], PartyAction::StepOut];
        yield 'return' => [['type' => 'party.return'], PartyAction::Return];
    }

    /** @param array<string, mixed> $message */
    #[DataProvider('stepsOutAndBack')]
    public function testStepMessagesTakeTheSenderOutOfThePartyAndBack(array $message, PartyAction $action): void
    {
        $received = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SteerPartyCommand::class => [static function (SteerPartyCommand $command) use (&$received): PartyTurnResult {
                $received[] = $command;

                return self::turn($command->sessionId, revision: 3);
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002'), 'requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000bb'], JSON_THROW_ON_ERROR));

        self::assertCount(1, $received);
        self::assertSame($action, $received[0]->action);
        $this->assertLastPushMatches(1, 'party.state', ['requestId' => '0193b3c4-1d2e-7f00-8a00-0000000000bb', 'revision' => 3]);
    }

    public function testAPartyReportCarriesThePlayersStateAndIsAnsweredWithThePartyWithoutARevision(): void
    {
        $received = null;
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            ReportPartyPlaybackCommand::class => [static function (ReportPartyPlaybackCommand $command) use (&$received): PartyTurnResult {
                $received = $command;

                return self::turn($command->sessionId);
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $item = str_repeat('i', 21);

        $controller->onMessage(1, json_encode([
            'type' => 'party.report',
            'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002'),
            'deviceId' => 'living-room-tv',
            'itemId' => $item,
            'health' => 'buffering',
            'position' => 12,
            'drift' => -0.5,
            'loaded' => true,
            'ended' => false,
        ], JSON_THROW_ON_ERROR));

        self::assertInstanceOf(ReportPartyPlaybackCommand::class, $received);
        self::assertSame('01900000-0000-7000-8000-000000000001', $received->userId->toString());
        self::assertSame('living-room-tv', $received->deviceId);
        self::assertSame($item, $received->itemId?->toString());
        self::assertSame(SyncHealth::Buffering, $received->health);
        self::assertSame(12.0, $received->position);
        self::assertSame(-0.5, $received->drift);
        self::assertTrue($received->loaded);
        self::assertFalse($received->ended);
        $answer = $this->lastPushedPayload();
        self::assertSame('party.state', $answer['type'] ?? null);
        self::assertArrayNotHasKey('revision', $answer, 'A report is no command.');
    }

    public function testAClockSampleAnswersWithThePartyClockAndEchoesTheClientsTime(): void
    {
        $this->bus->method('dispatch')->willReturnCallback(static function (): never {
            self::fail('A clock sample changes no party.');
        });
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $this->controller->onMessage(1, '{"type":"party.time","clientTime":1765540800123.5}');
        $this->assertLastPushMatches(1, 'party.time', ['serverTime' => '2026-12-12T12:00:00.250+00:00', 'clientTime' => 1765540800123.5]);

        $this->controller->onMessage(1, '{"type":"party.time","clientTime":"soon"}');
        self::assertSame(['type' => 'party.time', 'serverTime' => '2026-12-12T12:00:00.250+00:00'], $this->lastPushedPayload());
    }

    public function testAJoinFromAPlayerNamesItsDeviceAndIsAnsweredWithThePartyState(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $devices = [];
        $controller = $this->controllerWithJoinHandler(static function (JoinPartySessionCommand $command) use (&$devices): PartyMembership {
            $devices[] = $command->getDeviceId();

            return new PartyMembership(PartyParticipant::join($command->getUserId(), $command->getSessionId()), MemberRole::Member);
        }, new ResultStampMiddleware([PartyMemberResultStamp::class]));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId), 'deviceId' => 'living-room-tv'], JSON_THROW_ON_ERROR));

        self::assertSame(['living-room-tv'], $devices);
        $toSender = array_values(array_filter($this->allPushedPayloads(), static fn(array $push): bool => $push['fd'] === 1));
        self::assertSame(['party.joined', 'party.state', 'party.member_event'], array_map(static fn(array $push): string => $push['payload']['type'], $toSender));
        self::assertSame(self::publicId($sessionId), $toSender[1]['payload']['party']['publicId']);
    }

    public function testAJoinWithADeviceIdThatIsNoTextIsRefusedBeforeThePartyIsLookedUp(): void
    {
        $this->bus->method('dispatch')->willReturnCallback(static function (): never {
            self::fail('A malformed join must not reach the message bus.');
        });
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => str_repeat('u', 21), 'deviceId' => 42], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => '"deviceId" must be a string.', 'reason' => 'invalid_message']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the message without the party it names, and what an unknown party answers */
    public static function messagesToAPartyTheSenderIsNotAMemberOf(): iterable
    {
        yield 'leave' => [['type' => 'party.leave'], 'Invalid public identity'];
        yield 'play' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001', 'action' => 'play', 'position' => 12.5], 'Invalid public identity'];
        yield 'pause' => [['type' => 'party.command', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000002', 'action' => 'pause'], 'Invalid public identity'];
        yield 'step out' => [['type' => 'party.step', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000003'], 'Invalid public identity'];
        yield 'return' => [['type' => 'party.return', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000004'], 'Invalid public identity'];
        yield 'report' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'in_sync'], 'Invalid public identity'];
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
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $controller->onOpen(2, '01900000-0000-7000-8000-000000000003', 'token-2', null);
        $this->registry->joinRoom($room, 2);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));
        $controller->onMessage(1, json_encode([...$message, 'sessionId' => str_repeat('u', 21)], JSON_THROW_ON_ERROR));

        // One frame each, to the sender alone: the member in the party's room hears nothing.
        $frame = ['type' => 'error', 'message' => $answer, 'reason' => 'party_not_found', ...self::echoed($message)];
        self::assertSame([['fd' => 1, 'payload' => $frame], ['fd' => 1, 'payload' => $frame]], $this->allPushedPayloads());
        [$hidden, $missing] = $this->pushedFrames();
        self::assertSame($missing, $hidden, 'A non-member hears what an unknown party answers, byte for byte.');
        self::assertSame([2], $this->registry->getRoomMembers($room));
    }

    public function testAPlayWithANullPositionIsDispatchedLikeAPlayWithoutOne(): void
    {
        $sessionId = '01900000-0000-7000-8000-000000000002';
        $identities = $this->createStub(WebSocketIdentityLookupInterface::class);
        $identities->method('partyIdForMember')->willReturn(Uuid::fromString($sessionId));
        $positions = [];
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SteerPartyCommand::class => [static function (SteerPartyCommand $command) use (&$positions): PartyTurnResult {
                $positions[] = $command->position;

                return self::turn($command->sessionId, revision: 1);
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        foreach ([['position' => null], []] as $position) {
            $controller->onMessage(1, json_encode(['type' => 'party.command', 'requestId' => Uuid::v4()->toString(), 'action' => 'play', 'sessionId' => self::publicId($sessionId), ...$position], JSON_THROW_ON_ERROR));
        }

        self::assertSame([null, null], $positions);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> the malformed message without the party it names, and what its sender is told */
    public static function malformedPartyMessages(): iterable
    {
        $request = '0193b3c4-1d2e-7f00-8a00-000000000001';
        yield 'a command with an unknown action' => [['type' => 'party.command', 'requestId' => $request, 'action' => 'rewind'], '"rewind" is no party action.'];
        // Stepping out and back have messages of their own; a command steers playback.
        yield 'a command to step out' => [['type' => 'party.command', 'requestId' => $request, 'action' => 'step_out'], 'party.command steers playback; stepping out and back are party.step and party.return.'];
        yield 'a command without an action' => [['type' => 'party.command', 'requestId' => $request], '"action" must be a string.'];
        yield 'a command with an action that is not text' => [['type' => 'party.command', 'requestId' => $request, 'action' => ['play']], '"action" must be a string.'];
        yield 'a command without a request ID' => [['type' => 'party.command', 'action' => 'pause'], '"requestId" must be a string.'];
        yield 'a command whose request ID is no UUID' => [['type' => 'party.command', 'requestId' => 'again', 'action' => 'pause'], 'A request ID is a UUID.'];
        yield 'a seek without a position' => [['type' => 'party.command', 'requestId' => $request, 'action' => 'seek'], 'A seek needs a position.'];
        yield 'a seek to a text position' => [['type' => 'party.command', 'requestId' => $request, 'action' => 'seek', 'position' => '12.5'], '"position" must be a number.'];
        yield 'a seek before the start' => [['type' => 'party.command', 'requestId' => $request, 'action' => 'seek', 'position' => -1], 'A position is a finite number of seconds from the start.'];
        yield 'a setting without its value' => [['type' => 'party.command', 'requestId' => $request, 'action' => 'set_shared_control'], 'Changing a setting needs "enabled".'];
        yield 'a step without a request ID' => [['type' => 'party.step'], '"requestId" must be a string.'];
        yield 'a report without a device' => [['type' => 'party.report', 'health' => 'in_sync'], '"deviceId" must be a string.'];
        yield 'a report with an empty device' => [['type' => 'party.report', 'deviceId' => '', 'health' => 'in_sync'], 'A device ID is 1 to 128 characters.'];
        yield 'a report with an unknown health' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'fine'], 'A sync health is in_sync, catching_up, buffering or no_stream.'];
        yield 'a report about an item that is no public ID' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'in_sync', 'itemId' => 'item-1'], 'An item ID is a party item\'s public ID.'];
        yield 'a report whose loaded flag is text' => [['type' => 'party.report', 'deviceId' => 'phone', 'health' => 'in_sync', 'loaded' => 'yes'], '"loaded" must be true or false.'];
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
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($this->bus));
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $controller->onOpen(2, '01900000-0000-7000-8000-000000000003', 'token-2', null);
        $this->registry->joinRoom($room, 1);
        $this->registry->joinRoom($room, 2);
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode([...$message, 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));
        $controller->onMessage(1, json_encode([...$message, 'sessionId' => str_repeat('u', 21)], JSON_THROW_ON_ERROR));

        $frame = ['type' => 'error', 'message' => $answer, 'reason' => 'invalid_message', ...self::echoed($message)];
        self::assertSame([['fd' => 1, 'payload' => $frame], ['fd' => 1, 'payload' => $frame]], $this->allPushedPayloads());
    }

    public function testARequestIdThatIsNoUuidIsNotEchoed(): void
    {
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'party.command', 'sessionId' => str_repeat('u', 21), 'requestId' => 'again', 'action' => 'pause'], JSON_THROW_ON_ERROR));
        self::assertSame(['type' => 'error', 'message' => 'A request ID is a UUID.', 'reason' => 'invalid_message'], $this->lastPushedPayload());

        $this->controller->onMessage(1, json_encode(['type' => 'bogus.type', 'requestId' => 42], JSON_THROW_ON_ERROR));
        self::assertSame(['type' => 'error', 'message' => 'Unknown message type: "bogus.type"', 'reason' => 'unknown_message_type'], $this->lastPushedPayload());
    }

    public function testAPartyLeaveThatFailsNamesTheFailure(): void
    {
        $this->bus->method('dispatch')->willThrowException(new \RuntimeException('Database unavailable'));
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $this->controller->onMessage(1, json_encode(['type' => 'party.leave', 'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002')], JSON_THROW_ON_ERROR));

        self::assertSame(['type' => 'error', 'message' => 'Failed to leave party session', 'reason' => 'party_leave_failed'], $this->lastPushedPayload());
    }

    public function testAPartyCommandThatFailsNamesTheFailureAndEchoesItsRequestId(): void
    {
        $this->bus->method('dispatch')->willThrowException(new \RuntimeException('Database unavailable'));
        $this->controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        $requestId = Uuid::v4()->toString();

        $this->controller->onMessage(1, json_encode(['type' => 'party.command', 'sessionId' => self::publicId('01900000-0000-7000-8000-000000000002'), 'requestId' => $requestId, 'action' => 'pause'], JSON_THROW_ON_ERROR));

        self::assertSame(['type' => 'error', 'message' => 'Party operation failed', 'reason' => 'party_operation_failed', 'requestId' => $requestId], $this->lastPushedPayload());
    }

    public function testAClockSampleThePartyClockCannotAnswerNamesTheFailure(): void
    {
        $parties = $this->createStub(PartySocketInterface::class);
        $parties->method('time')->willThrowException(new \LogicException('The party clock answered no instant.'));
        $controller = new WebSocketController($this->registry, $this->pusher, $this->bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $parties);
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);

        $controller->onMessage(1, '{"type":"party.time","clientTime":1765540800123.5}');

        self::assertSame(['type' => 'error', 'message' => 'Party clock unavailable', 'reason' => 'party_clock_unavailable'], $this->lastPushedPayload());
    }

    /** @return iterable<string, array{\Throwable, string, string}> what playback coordination throws, and the message and reason the client gets */
    public static function refusedPlaybackControls(): iterable
    {
        yield 'a control for a revision that has advanced' => [
            new ConflictException('Playback revision conflict.', ['reason' => 'playback_control_stale_revision']),
            'Playback revision conflict.',
            'playback_control_stale_revision',
        ];
        yield 'a conflict without a reason' => [new ConflictException('The device that has playback has not answered the last request yet. Try again in a moment.'), 'The device that has playback has not answered the last request yet. Try again in a moment.', 'playback_refused'];
        yield 'an invalid control' => [new InvalidInputException('Invalid playback action.'), 'Invalid playback action.', 'playback_refused'];
        yield 'a failure' => [new \RuntimeException('Database unavailable'), 'Playback coordination failed.', 'playback_failed'];
    }

    #[DataProvider('refusedPlaybackControls')]
    public function testARefusedPlaybackControlNamesItsReasonAndEchoesItsRequestId(\Throwable $thrown, string $message, string $reason): void
    {
        $this->listeningSessions->method('coordinate')->willThrowException($thrown);
        $this->controller->onOpen(1, Uuid::v7()->toString(), 'token-1', null);
        $requestId = Uuid::v4()->toString();

        $this->controller->onMessage(1, json_encode(['type' => 'session.control', 'requestId' => $requestId, 'expectedRevision' => 3, 'action' => 'pause'], JSON_THROW_ON_ERROR));

        self::assertSame(['type' => 'session.error', 'message' => $message, 'reason' => $reason, 'requestId' => $requestId], $this->lastPushedPayload());
    }

    // --- Rate limiting ---

    public function testRateLimitTriggersAfterMaxMessagesPerSecond(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        for ($i = 0; $i < 30; ++$i) {
            $this->controller->onMessage(1, json_encode(['type' => 'ping']));
        }

        $all = $this->allPushedPayloads();
        $pongCount = array_filter($all, fn(array $m): bool => $m['payload']['type'] === 'pong');
        $this->assertCount(30, $pongCount);

        $this->controller->onMessage(1, json_encode(['type' => 'party.step', 'requestId' => '0193b3c4-1d2e-7f00-8a00-000000000001']));

        self::assertSame(['type' => 'error', 'message' => 'Rate limit exceeded', 'reason' => 'rate_limited'], $this->lastPushedPayload());
        // 1 (connected) + 30 (pong) + 1 (rate limit error) = 32
        $this->assertCount(32, $this->pushedMessages);
    }

    public function testFramesOverTheRateLimitAreRefusedBeforeTheyAreDecoded(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

        for ($i = 0; $i < 31; ++$i) {
            $this->controller->onMessage(1, '{not json');
        }

        $messages = array_column(array_column($this->allPushedPayloads(), 'payload'), 'message');
        self::assertCount(30, array_keys($messages, 'Invalid JSON', true));
        self::assertSame(['type' => 'error', 'message' => 'Rate limit exceeded', 'reason' => 'rate_limited'], $this->lastPushedPayload());
    }

    public function testSustainedTrafficOverTheRateLimitClosesTheSocketWithPolicyViolation(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);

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
        $this->controller->onOpen(1, 'user-1', 'token-1', null);
        $pushedBefore = count($this->pushedMessages);

        $this->controller->onMessage(1, json_encode(['type' => 'ping', 'padding' => str_repeat('a', 65536)]));

        self::assertSame([['fd' => 1, 'code' => 1009, 'reason' => 'Message too big']], $this->closedConnections);
        self::assertCount($pushedBefore, $this->pushedMessages, 'An oversized frame gets no answer.');
    }

    public function testAFrameAtTheSizeCapIsHandled(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);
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
        $this->controller->onOpen(1, 'user-1', 'token-1', null);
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
        $this->controller->onOpen(1, 'user-1', 'token-1', null);
        $this->registry->joinRoom('room:123', 1);

        $this->assertSame([1], $this->registry->getRoomMembers('room:123'));

        $this->controller->onClose(1);

        $this->assertConnectionMissing(1);
        $this->assertSame([], $this->registry->getRoomMembers('room:123'));
    }

    // --- Identity ---

    public function testAuthReconnectIsAnUnknownMessageAndTheConnectionKeepsItsIdentity(): void
    {
        $this->controller->onOpen(1, 'user-1', 'token-1', null);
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
        $listener = new LivePartyRoomListener(
            new SwooleLivePartyRooms($workers, $this->registry, $this->pusher),
            $this->parties,
            $partyIdentities,
            $this->createStub(PartyMemberPortInterface::class),
            $this->createStub(PartySocketInterface::class),
            new NullLogger(),
        );
        $events = new EventDispatcher();
        $events->addListener(MemberLeft::class, $listener->onMemberLeft(...));
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            LeavePartySessionCommand::class => [static function (LeavePartySessionCommand $command) use ($events): void {
                $events->dispatch(new MemberLeft($command->getSessionId(), $command->getUserId()));
            }],
        ]))]);
        $controller = new WebSocketController($this->registry, $this->pusher, $bus, new JsonEncoder(), $this->listeningSessions, $this->identities, $this->createStub(LiveSubscriptions::class), $this->createStub(DiscMenuPushInterface::class), $this->partySocket($bus));
        $controller->onOpen(1, $leaver, 'token-1', null);
        $controller->onOpen(2, $leaver, 'token-2', null);
        $controller->onOpen(3, $member, 'token-3', null);
        foreach ([1, 2, 3] as $fd) {
            $this->registry->joinRoom($room, $fd);
        }
        $this->pushedMessages = [];

        $controller->onMessage(1, json_encode(['type' => 'party.leave', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        self::assertSame([3], $this->registry->getRoomMembers($room));
        self::assertSame([[
            'fd' => 3,
            // The stubbed member port holds no participation, so no leave reason is recorded.
            'payload' => ['type' => 'party.member_event', 'sessionId' => self::publicId($sessionId), 'action' => 'leave', 'userId' => self::publicId($leaver), 'reason' => null],
        ]], $this->allPushedPayloads());
    }

    // --- Registrations the registry refuses ---

    public function testOnOpenOverTheUserLimitClosesTheConnectionWithoutRegisteringIt(): void
    {
        for ($fd = 1; $fd <= 10; ++$fd) {
            $this->controller->onOpen($fd, 'user-1', 'token-' . $fd, null);
        }
        $this->pushedMessages = [];

        $this->controller->onOpen(11, 'user-1', 'token-11', null);

        self::assertSame([['fd' => 11, 'code' => 1008, 'reason' => 'Too many connections for this user']], $this->closedConnections);
        self::assertSame([], $this->pushedMessages, 'A refused connection was told it is connected.');
        $this->assertConnectionMissing(11);
        $this->controller->onMessage(11, '{"type":"ping"}');
        $this->assertLastPushMatches(11, 'error', ['message' => 'Not authenticated', 'reason' => 'not_authenticated']);
    }

    public function testOnOpenWhenTheConnectionTableIsFullClosesTheConnectionWithoutRegisteringIt(): void
    {
        self::fillTable($this->registryTable('connections'), ['user_id' => 'filler', 'worker_id' => 0, 'connected_at' => 0]);

        $this->controller->onOpen(1, 'user-1', 'token-1', null);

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
        $controller->onOpen(1, '01900000-0000-7000-8000-000000000001', 'token-1', null);
        self::fillTable($this->registryTable('roomMembers'), ['joined_at' => 0]);

        $controller->onMessage(1, json_encode(['type' => 'party.join', 'sessionId' => self::publicId($sessionId)], JSON_THROW_ON_ERROR));

        $this->assertLastPushMatches(1, 'error', ['message' => 'Room limit reached; try again later', 'reason' => 'room_limit_reached']);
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
            $this->partySocket($this->bus),
        );
        $controller->onOpen(3, $owner->toString(), 'token-3', null);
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

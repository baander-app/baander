<?php

declare(strict_types=1);

namespace App\Shared\Interface\Controller;

use App\Party\Application\Command\JoinPartySessionCommand;
use App\Party\Application\Command\LeavePartySessionCommand;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\LiveUpdates\LiveSubscription;
use App\Shared\Application\LiveUpdates\LiveSubscriptions;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Shared\Application\Port\DiscMenuPushInterface;
use App\Shared\Application\Port\ListeningSessionInteractionInterface;
use App\Shared\Application\Port\PartySocketInterface;
use App\Shared\Application\Port\WebSocketIdentityLookupInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Messenger\Stamp\PartyMemberResultStamp;
use App\Shared\Infrastructure\Swoole\ConnectionTurns;
use App\Shared\Infrastructure\Swoole\WebSocketConnectionRegistry;
use App\Shared\Infrastructure\Swoole\WebSocketPusher;
use App\Shared\Infrastructure\Swoole\WebSocketRegistrationRefused;
use App\Shared\Interface\WebSocket\WebSocketAuthority;
use App\Shared\Interface\WebSocket\WebSocketErrorReason;
use App\Shared\Interface\WebSocket\WebSocketRoomPolicy;
use App\Transcode\Application\Command\UpdateTranscodePositionCommand;
use Closure;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use SwooleBundle\SwooleBundle\Bridge\Symfony\HttpKernel\AbstractWebSocketController;
use Symfony\Component\Uid\Uuid as SymfonyUuid;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Throwable;
use function count;
use function is_array;
use function is_string;

final class WebSocketController extends AbstractWebSocketController
{
    private const int MAX_MESSAGES_PER_SECOND = 30;

    /** Frames past the rate limit are refused; at this many in one second the socket is closed. */
    private const int CLOSE_AT_MESSAGES_PER_SECOND = 300;

    /**
     * Largest frame a client may send. Swoole's package_max_length also bounds HTTP
     * request bodies, so it stays large and the controller enforces this cap.
     */
    private const int MAX_FRAME_BYTES = 65536;

    /** Frames of one socket that wait while an earlier one is handled; the next is refused as over the rate limit. */
    private const int MAX_WAITING_FRAMES = 32;

    private const int CLOSE_POLICY_VIOLATION = 1008;
    private const int CLOSE_MESSAGE_TOO_BIG = 1009;

    /** @var array<int, string> FD => userId (populated on open, cleared on close) */
    private array $fdUsers = [];

    /** @var array<int, WebSocketAuthority> FD => what the connection's token may send (populated on open, cleared on close) */
    private array $authorities = [];

    /** @var array<int, int> */
    private array $connectionGenerations = [];
    private int $nextConnectionGeneration = 0;

    /** @var array<int, list<float>> FD => list of microsecond timestamps */
    private array $rateLimitWindows = [];

    /** @var array<int, true> FDs this controller closed; their remaining frames are dropped. */
    private array $closingFds = [];
    /** @var array<int, string> FD => paired companion id for companion channel connections */
    private array $companionIds = [];

    private readonly ConnectionTurns $turns;

    public function __construct(
        private readonly WebSocketConnectionRegistry $registry,
        private readonly WebSocketPusher $pusher,
        private readonly MessageBusInterface $bus,
        private readonly JsonEncoder $jsonEncoder,
        private readonly ListeningSessionInteractionInterface $listeningSessions,
        private readonly WebSocketIdentityLookupInterface $identities,
        private readonly LiveSubscriptions $liveSubscriptions,
        private readonly DiscMenuPushInterface $discMenus,
        private readonly PartySocketInterface $parties,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?CompanionAssociationInterface $companions = null,
    ) {
        $this->turns = new ConnectionTurns();
    }

    /** The first turn of a socket: a close that arrives during the upgrade would find nothing to clean up yet. */
    public function onHandshake(int $fd, Closure $upgrade): void
    {
        $this->turns->run($fd, $upgrade);
    }

    /** @param list<string>|null $scopes the scopes a delegated token holds; null for a first-party token */
    public function onOpen(int $fd, string $userId, string $accessTokenId, ?array $scopes): void
    {
        $companionId = str_starts_with($accessTokenId, 'companion:') ? substr($accessTokenId, 10) : null;
        if ($companionId !== null) {
            $context = $this->companions?->channelContext($companionId);
            if ($context === null || ($context['user_id'] ?? null) !== $userId) {
                $this->pusher->close($fd, 1008, 'Companion authority is invalid');

                return;
            }
        }
        if (!$this->register($fd, $userId, $accessTokenId, new WebSocketAuthority($scopes))) {
            return;
        }
        if ($companionId !== null) {
            $this->companionIds[$fd] = $companionId;
        }

        $this->logger?->debug('WebSocket connected', ['fd' => $fd, 'userId' => $userId, 'workerId' => $this->registry->getWorkerId()]);

        $this->pusher->pushToConnection($fd, ['type' => 'connected']);
    }

    /**
     * Registers the connection, or closes it when the registry refuses it. A refused
     * connection must not stay open: it would get no pushes or broadcasts.
     */
    private function register(int $fd, string $userId, string $accessTokenId, WebSocketAuthority $authority): bool
    {
        try {
            $this->registry->addConnection($fd, $userId, $this->registry->getWorkerId(), $accessTokenId);
        } catch (WebSocketRegistrationRefused $refused) {
            unset($this->fdUsers[$fd], $this->authorities[$fd], $this->connectionGenerations[$fd], $this->playbackEndpoints[$fd]);
            $this->logger?->warning('WebSocket connection refused', [
                'fd' => $fd, 'userId' => $userId, 'reason' => $refused->getMessage(),
            ]);
            $this->pusher->close($fd, $refused->closeCode, $refused->closeReason);

            return false;
        }
        $this->fdUsers[$fd] = $userId;
        $this->authorities[$fd] = $authority;
        $this->connectionGenerations[$fd] = ++$this->nextConnectionGeneration;
        unset($this->playbackEndpoints[$fd]);

        return true;
    }

    /**
     * Adds the connection to a broadcast room. Sends the error and returns false when
     * the registry refuses the membership.
     *
     * @param array<array-key, mixed> $payload the message that joins the room
     */
    private function joinBroadcastRoom(int $fd, string $userId, string $room, array $payload): bool
    {
        try {
            $this->registry->joinRoom($room, $fd);
        } catch (WebSocketRegistrationRefused $refused) {
            $this->logger?->warning('WebSocket room join refused', [
                'fd' => $fd, 'userId' => $userId, 'room' => $room, 'reason' => $refused->getMessage(),
            ]);
            $this->pushError($fd, WebSocketErrorReason::RoomLimitReached, 'Room limit reached; try again later', $payload);

            return false;
        }

        return true;
    }

    /** Size and rate are judged when a frame arrives; its work waits for the work of the socket's earlier frames. */
    public function onMessage(int $fd, string $data): void
    {
        if (isset($this->closingFds[$fd])) {
            return;
        }

        if (strlen($data) > self::MAX_FRAME_BYTES) {
            $this->logger?->warning('WebSocket frame too big', ['fd' => $fd, 'bytes' => strlen($data)]);
            $this->closeAbusiveConnection($fd, self::CLOSE_MESSAGE_TOO_BIG, 'Message too big');

            return;
        }

        $framesInLastSecond = $this->recordFrame($fd);
        if ($framesInLastSecond >= self::CLOSE_AT_MESSAGES_PER_SECOND) {
            $this->logger?->warning('WebSocket closed for sustained rate limit excess', ['fd' => $fd]);
            $this->closeAbusiveConnection($fd, self::CLOSE_POLICY_VIOLATION, 'Message rate limit exceeded');

            return;
        }

        if ($framesInLastSecond > self::MAX_MESSAGES_PER_SECOND) {
            $this->logger?->warning('WebSocket rate limited', ['fd' => $fd]);

            $this->pushError($fd, WebSocketErrorReason::RateLimited, 'Rate limit exceeded');

            return;
        }

        if (!$this->turns->run($fd, fn () => $this->handle($fd, $data), self::MAX_WAITING_FRAMES)) {
            $this->logger?->warning('WebSocket frame refused behind waiting ones', ['fd' => $fd]);
            // Names the request, so that the client can send it again.
            $payload = json_decode($data, true);
            $this->pushError($fd, WebSocketErrorReason::RateLimited, 'Too many messages are waiting', is_array($payload) ? $payload : null);
        }
    }

    private function handle(int $fd, string $data): void
    {
        // The server may have closed the socket since, for an earlier frame or because the session has ended.
        if (isset($this->closingFds[$fd]) || $this->registry->isEnded($fd)) {
            return;
        }

        $payload = $this->deserialize($fd, $data);
        if ($payload === null) {
            return;
        }

        $userId = $this->fdUsers[$fd] ?? '';
        if ($userId === '') {
            $this->logger?->warning('WebSocket message from unauthenticated connection', ['fd' => $fd]);

            $this->pushError($fd, WebSocketErrorReason::NotAuthenticated, 'Not authenticated', $payload);

            return;
        }

        $type = $payload['type'];
        $this->logger?->debug('WebSocket message', ['fd' => $fd, 'userId' => $userId, 'type' => $type]);

        $authority = $this->authorities[$fd] ?? null;
        if ($authority === null || !$authority->allows($type)) {
            $this->pushError($fd, WebSocketErrorReason::InsufficientScope, 'The access token does not grant this message.', $payload);

            return;
        }

        if (isset($this->companionIds[$fd])) {
            $companionId = $this->companionIds[$fd];
            if ($this->companions?->channelContext($companionId) === null) {
                $this->pushError($fd, WebSocketErrorReason::PlaybackRefused, 'Companion authority is invalid.', $payload);
                $this->pusher->close($fd, 1008, 'Companion authority is invalid');

                return;
            }
            if ($type === 'session.endpoint') {
                try {
                    $payload = $this->companions->endpointInput($companionId, $payload);
                } catch (Throwable $error) {
                    $this->pushError($fd, WebSocketErrorReason::InvalidMessage, $error->getMessage(), $payload);

                    return;
                }
            } elseif ($type === 'session.control' && !$this->companionControlAllowed($fd, $userId, $payload)) {
                $this->pushError($fd, WebSocketErrorReason::PlaybackRefused, 'The companion may control only its active playback.', $payload);

                return;
            }
        }

        match ($type) {
            'live.subscribe' => $this->handleLiveSubscribe($fd, $userId, $authority, $payload),
            'ping' => $this->pusher->pushToConnection($fd, ['type' => 'pong']),
            'room.join' => $this->handleRoomJoin($fd, $userId, $payload),
            'room.leave' => $this->handleRoomLeave($fd, $payload),
            'party.join' => $this->handlePartyJoin($fd, $userId, $payload),
            'party.leave' => $this->handlePartyLeave($fd, $userId, $payload),
            'party.command', 'party.step', 'party.return', 'party.report' => $this->handlePartyMessage($fd, $userId, $payload, $type),
            'party.time' => $this->handlePartyTime($fd, $payload),
            'session.endpoint' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'endpoint'),
            'session.transfer' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'transfer'),
            'session.ack' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'ack'),
            'session.control' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'control'),
            'session.observe' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'observe'),
            'session.reconcile' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'reconcile'),
            'session.snapshot' => $this->handlePlaybackCoordination($fd, $userId, $payload, 'snapshot'),
            'transcode.position' => $this->handleTranscodePosition($fd, $userId, $payload),
            'disc_menu.watch' => $this->handleDiscMenuWatch($fd, $userId, $payload),
            'disc_menu.unwatch' => $this->discMenus->unwatch($fd, is_string($payload['sessionId'] ?? null) ? $payload['sessionId'] : null),
            default => $this->pushError($fd, WebSocketErrorReason::UnknownMessageType, sprintf('Unknown message type: "%s"', $type), $payload),
        };
    }

    /**
     * An error frame: the message, the reason a client tells errors apart by, and the request ID of
     * the message it answers when that is a UUID, so the client can match it to its request.
     *
     * @param array<array-key, mixed>|null $payload the decoded message the frame answers
     * @return array{type: string, message: string, reason: string, requestId?: string}
     */
    private static function errorFrame(WebSocketErrorReason|string $reason, string $message, ?array $payload = null, string $type = 'error'): array
    {
        $frame = [
            'type' => $type,
            'message' => $message,
            'reason' => $reason instanceof WebSocketErrorReason ? $reason->value : $reason,
        ];
        $requestId = $payload['requestId'] ?? null;
        if (is_string($requestId) && SymfonyUuid::isValid($requestId)) {
            $frame['requestId'] = $requestId;
        }

        return $frame;
    }

    /** @param array<array-key, mixed>|null $payload the decoded message the error answers */
    private function pushError(int $fd, WebSocketErrorReason $reason, string $message, ?array $payload = null): void
    {
        $this->pusher->pushToConnection($fd, self::errorFrame($reason, $message, $payload));
    }

    private static function conflictReason(Throwable $cause): ?string
    {
        $reason = $cause instanceof ConflictException ? $cause->details['reason'] ?? null : null;

        return is_string($reason) ? $reason : null;
    }

    /** @return array<array-key, mixed>|null */
    private function deserialize(int $fd, string $data): ?array
    {
        try {
            $payload = $this->jsonEncoder->decode($data, 'json');
        } catch (NotEncodableValueException) {
            $this->pushError($fd, WebSocketErrorReason::InvalidJson, 'Invalid JSON');

            return null;
        }

        if (!is_array($payload) || !isset($payload['type']) || !is_string($payload['type']) || $payload['type'] === '') {
            $this->pushError(
                $fd,
                WebSocketErrorReason::InvalidMessage,
                'Invalid message format: must be JSON with a "type" field',
                is_array($payload) ? $payload : null,
            );

            return null;
        }

        return $payload;
    }

    /** @param array<array-key, mixed> $payload */
    private function handleLiveSubscribe(int $fd, string $userId, WebSocketAuthority $authority, array $payload): void
    {
        try {
            LiveSubscription::fromArray($payload);
        } catch (InvalidArgumentException) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'Invalid live subscription', $payload);
            return;
        }
        $this->liveSubscriptions->subscribe($fd, Uuid::fromString($userId), $authority->isFirstParty());
    }

    /**
     * Pushes the player's disc menu session to this connection from now on. The first push
     * answers the watch; a refused watch leaves the player reading the session over HTTP.
     *
     * @param array<array-key, mixed> $payload
     */
    private function handleDiscMenuWatch(int $fd, string $userId, array $payload): void
    {
        $sessionId = $payload['sessionId'] ?? null;
        $clientId = $payload['requestId'] ?? null;
        if (!is_string($sessionId) || !is_string($clientId)
            || !$this->discMenus->watch($fd, Uuid::fromString($userId), $sessionId, $clientId)
        ) {
            $this->pusher->pushToConnection($fd, [
                'type' => 'disc_menu.watch_refused',
                'sessionId' => is_string($sessionId) ? mb_substr($sessionId, 0, 64) : null,
            ]);
        }
    }

    /** Records a frame and answers how many frames the connection sent in the last second. */
    private function recordFrame(int $fd): int
    {
        $now = microtime(true);
        $window = $this->rateLimitWindows[$fd] ?? [];
        $window = array_filter($window, fn(float $t): bool => $now - $t < 1.0);
        $window[] = $now;
        $this->rateLimitWindows[$fd] = array_values($window);

        return count($window);
    }

    private function closeAbusiveConnection(int $fd, int $code, string $reason): void
    {
        $this->closingFds[$fd] = true;
        unset($this->rateLimitWindows[$fd]);
        $this->pusher->close($fd, $code, $reason);
    }

    /** @param array<array-key, mixed> $payload */
    private function handleRoomJoin(int $fd, string $userId, array $payload): void
    {
        $room = $payload['room'] ?? null;
        if (!is_string($room) || $room === '') {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'room.join requires a non-empty "room" field', $payload);

            return;
        }

        // A room's members receive its broadcasts, so no room is joined by name:
        // WebSocketRoomPolicy lists the rooms and the message that joins each.
        [$reason, $refusal] = WebSocketRoomPolicy::clientJoinRefusal($room);
        $this->logger?->warning('WebSocket room join refused', [
            'fd' => $fd, 'userId' => $userId, 'room' => $room, 'reason' => $refusal,
        ]);
        $this->pushError($fd, $reason, $refusal, $payload);
    }

    /** @param array<array-key, mixed> $payload */
    private function handleRoomLeave(int $fd, array $payload): void
    {
        $room = $payload['room'] ?? null;
        if (!is_string($room) || $room === '') {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'room.leave requires a non-empty "room" field', $payload);

            return;
        }

        $this->registry->leaveRoom($room, $fd);
        $this->logger?->debug('Room left', ['fd' => $fd, 'room' => $room]);

        $this->pusher->pushToConnection($fd, [
            'type' => 'room.left',
            'room' => $room,
        ]);
    }

    private function partyId(string $publicId): Uuid
    {
        $session = $this->identities->partyId(PublicId::fromString($publicId));
        if ($session === null) {
            throw new InvalidArgumentException('Party session not found.');
        }

        return $session;
    }

    /**
     * The party with the public ID when the user is a member of it. A party the user is not a
     * member of is refused exactly as an unknown one, so the message that names it gets the
     * answer an unknown party gets.
     */
    private function partyIdForMember(string $publicId, Uuid $userId): Uuid
    {
        return $this->identities->partyIdForMember(PublicId::fromString($publicId), $userId)
            ?? throw new InvalidArgumentException('Party session not found.');
    }

    /**
     * The `error` message for a party command its handler refused. A refusal that names its
     * reason, as the HTTP error body's `details.reason` does, keeps its message and carries the
     * code as `reason`; any other refusal says no more than that the operation was refused.
     *
     * @param array<array-key, mixed> $payload
     * @return array{type: string, message: string, reason: string, requestId?: string}
     */
    private static function partyRefusal(HandlerFailedException $failure, array $payload): array
    {
        $cause = HandlerFailure::cause($failure);
        $reason = self::conflictReason($cause);

        return $reason !== null
            ? self::errorFrame($reason, $cause->getMessage(), $payload)
            : self::errorFrame(WebSocketErrorReason::PartyOperationRefused, 'Party operation refused', $payload);
    }

    /**
     * The answer for a party that does not exist. A party the sender is not a member of gets the
     * same frame, so the two cannot be told apart.
     *
     * @param array<array-key, mixed> $payload
     * @return array{type: string, message: string, reason: string, requestId?: string}
     */
    private static function unknownParty(array $payload): array
    {
        return self::errorFrame(WebSocketErrorReason::PartyNotFound, 'Invalid public identity', $payload);
    }

    /** @param array<array-key, mixed> $payload */
    private function handlePartyJoin(int $fd, string $userId, array $payload): void
    {
        $sessionId = $payload['sessionId'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'party.join requires a "sessionId" field', $payload);

            return;
        }

        try {
            $this->parties->validate('party.join', $payload);
        } catch (InvalidInputException $invalid) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, $invalid->getMessage(), $payload);

            return;
        }

        try {
            $sessionUuid = $this->partyId($sessionId);
            $userUuid = Uuid::fromString($userId);
            $userPublicId = $this->identities->userPublicId($userUuid) ?? throw new \UnexpectedValueException('User not found.');
        } catch (InvalidArgumentException $e) {
            $this->pusher->pushToConnection($fd, self::unknownParty($payload));

            return;
        } catch (Throwable) {
            $this->pushError($fd, WebSocketErrorReason::IdentityLookupUnavailable, 'Identity lookup unavailable', $payload);

            return;
        }

        try {
            $device = $payload['deviceId'] ?? null;
            $envelope = $this->bus->dispatch(
                new JoinPartySessionCommand($userUuid, $sessionUuid, is_string($device) ? $device : null),
            );
            // ResultStampMiddleware on the default bus stamps the handler's membership.
            $role = $envelope->last(PartyMemberResultStamp::class)?->getMembership()->role->value
                ?? throw new \UnexpectedValueException('The join handler result carries no PartyMemberResultStamp.');
        } catch (HandlerFailedException $e) {
            // Not found means the party does not exist; every refusal of an existing party
            // carries its reason, as the HTTP join does.
            $this->pusher->pushToConnection($fd, HandlerFailure::cause($e) instanceof NotFoundException
                ? self::unknownParty($payload)
                : self::partyRefusal($e, $payload));

            return;
        } catch (Throwable $e) {
            $this->logger?->error('Party join failed', ['fd' => $fd, 'userId' => $userId, 'sessionId' => $sessionId, 'exception' => $e]);
            $this->pushError($fd, WebSocketErrorReason::PartyJoinFailed, 'Failed to join party session', $payload);

            return;
        }

        // Add to Swoole Table room for broadcasting. A refused membership keeps the
        // party membership: the user may already be a member through another
        // connection, so leaving the party here could remove that membership.
        $room = WebSocketRoomPolicy::partyRoom($sessionUuid->toString());
        if (!$this->joinBroadcastRoom($fd, $userId, $room, $payload)) {
            return;
        }
        if (!$this->staysInPartyRoom($fd, $room, $sessionId, $userUuid, $payload)) {
            return;
        }
        $this->logger?->info('Party joined', ['fd' => $fd, 'userId' => $userId, 'sessionId' => $sessionId, 'role' => $role]);

        $this->pusher->pushToConnection($fd, [
            'type' => 'party.joined',
            'sessionId' => $sessionId,
            'role' => $role,
        ]);
        $this->pushPartyState($fd, $sessionUuid, $userUuid);

        // Broadcast member event to room
        $this->pusher->broadcast($room, [
            'type' => 'party.member_event',
            'sessionId' => $sessionId,
            'action' => 'join',
            'userId' => $userPublicId->toString(),
            'role' => $role,
        ]);
    }

    /**
     * Sends a joined socket the party's timeline as its user sees it, so its player can follow
     * without waiting for the next change. A party that cannot be read leaves the socket joined and
     * is logged.
     */
    private function pushPartyState(int $fd, Uuid $sessionId, Uuid $userId): void
    {
        try {
            $this->pusher->pushToConnection($fd, $this->parties->state($sessionId)($userId));
        } catch (Throwable $e) {
            $this->logger?->error('Party state read failed', ['fd' => $fd, 'sessionId' => $sessionId->toString(), 'exception' => $e]);
        }
    }

    /**
     * Whether the user is still a member now that the socket is in the party's room. When they
     * are not, the socket leaves the room again and is answered as for an unknown party.
     *
     * The host can revoke the member once the join has committed. The revoke takes the member's
     * sockets out of the room, but a socket that enters only after that would stay and keep
     * receiving the party's broadcasts. When the membership cannot be read, the socket leaves the
     * room as well, so none stays in a room without a membership known to be behind it.
     *
     * @param array<array-key, mixed> $payload the `party.join` message
     */
    private function staysInPartyRoom(int $fd, string $room, string $partyPublicId, Uuid $userId, array $payload): bool
    {
        try {
            $refusal = $this->identities->partyIdForMember(PublicId::fromString($partyPublicId), $userId) === null
                ? self::unknownParty($payload)
                : null;
        } catch (Throwable) {
            $refusal = self::errorFrame(WebSocketErrorReason::IdentityLookupUnavailable, 'Identity lookup unavailable', $payload);
        }
        if ($refusal === null) {
            return true;
        }

        $this->registry->leaveRoom($room, $fd);
        $this->pusher->pushToConnection($fd, $refusal);

        return false;
    }

    /** @param array<array-key, mixed> $payload */
    private function handlePartyLeave(int $fd, string $userId, array $payload): void
    {
        $sessionId = $payload['sessionId'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'party.leave requires a "sessionId" field', $payload);

            return;
        }

        try {
            $userUuid = Uuid::fromString($userId);
            $sessionUuid = $this->partyIdForMember($sessionId, $userUuid);
        } catch (InvalidArgumentException) {
            $this->pusher->pushToConnection($fd, self::unknownParty($payload));

            return;
        } catch (Throwable) {
            $this->pushError($fd, WebSocketErrorReason::IdentityLookupUnavailable, 'Identity lookup unavailable', $payload);

            return;
        }

        try {
            $this->bus->dispatch(
                new LeavePartySessionCommand($userUuid, $sessionUuid),
            );
        } catch (HandlerFailedException $e) {
            $this->pusher->pushToConnection($fd, self::partyRefusal($e, $payload));

            return;
        } catch (Throwable) {
            $this->pushError($fd, WebSocketErrorReason::PartyLeaveFailed, 'Failed to leave party session', $payload);

            return;
        }

        // The leave handler's MemberLeft takes every socket of the user out of the
        // party room and tells the members left in it, as for a leave over HTTP.
        $this->logger?->info('Party left', ['fd' => $fd, 'userId' => $userId, 'sessionId' => $sessionId]);
    }

    /**
     * A member's `party.command`, `party.step`, `party.return` or `party.report`. The answer is the
     * `party.state` Party builds; a refusal is the `error` message its handler's failure maps to.
     *
     * @param array<array-key, mixed> $payload
     */
    private function handlePartyMessage(int $fd, string $userId, array $payload, string $type): void
    {
        $sessionId = $payload['sessionId'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, sprintf('%s requires a "sessionId" field', $type), $payload);

            return;
        }

        // The whole payload is checked before the party is looked up, so a malformed message
        // gets the same answer whether or not the party exists.
        try {
            $this->parties->validate($type, $payload);
        } catch (InvalidInputException $invalid) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, $invalid->getMessage(), $payload);

            return;
        }

        try {
            $userUuid = Uuid::fromString($userId);
            $sessionUuid = $this->partyIdForMember($sessionId, $userUuid);
        } catch (InvalidArgumentException) {
            $this->pusher->pushToConnection($fd, self::unknownParty($payload));

            return;
        } catch (Throwable) {
            $this->pushError($fd, WebSocketErrorReason::IdentityLookupUnavailable, 'Identity lookup unavailable', $payload);

            return;
        }

        try {
            $state = $this->parties->run($userUuid, $sessionUuid, $type, $payload);
        } catch (HandlerFailedException $e) {
            // A member whose participation ended meanwhile gets the answer an unknown party gets.
            $this->pusher->pushToConnection($fd, HandlerFailure::cause($e) instanceof NotFoundException
                ? self::unknownParty($payload)
                : self::partyRefusal($e, $payload));

            return;
        } catch (Throwable $e) {
            $this->logger?->error('Party message failed', ['fd' => $fd, 'userId' => $userId, 'type' => $type, 'exception' => $e]);
            $this->pushError($fd, WebSocketErrorReason::PartyOperationFailed, 'Party operation failed', $payload);

            return;
        }

        $this->pusher->pushToConnection($fd, $state);
    }

    /**
     * A clock sample: the server instant on the clock of the party timeline's anchor instants,
     * with the client's own `clientTime` echoed when it sent a number.
     *
     * @param array<array-key, mixed> $payload
     */
    private function handlePartyTime(int $fd, array $payload): void
    {
        try {
            $answer = ['type' => 'party.time', 'serverTime' => $this->parties->time()];
        } catch (Throwable $e) {
            $this->logger?->error('Party clock sample failed', ['fd' => $fd, 'exception' => $e]);
            $this->pushError($fd, WebSocketErrorReason::PartyClockUnavailable, 'Party clock unavailable', $payload);

            return;
        }

        $clientTime = $payload['clientTime'] ?? null;
        if (is_int($clientTime) || is_float($clientTime)) {
            $answer['clientTime'] = $clientTime;
        }

        $this->pusher->pushToConnection($fd, $answer);
    }

    /** @var array<int,array{incarnationId:string,capability:string}> */
    private array $playbackEndpoints = [];

    /** @param array<array-key,mixed> $payload */
    private function handlePlaybackCoordination(int $fd, string $userId, array $payload, string $operation): void
    {
        $generation = $this->connectionGenerations[$fd] ?? null;
        try {
            $bound = $this->playbackEndpoints[$fd] ?? null;
            if (in_array($operation, ['ack', 'observe', 'snapshot'], true) && $bound !== null) {
                if (isset($payload['incarnationId']) && $payload['incarnationId'] !== $bound['incarnationId']) {
                    throw new \DomainException('This connection does not own the endpoint.');
                }
                $payload['incarnationId'] = $bound['incarnationId'];
            }
            if (in_array($operation, ['ack', 'observe'], true) && $bound === null) {
                throw new \DomainException('Register an endpoint on this connection first.');
            }
            $owner = Uuid::fromString($userId);
            $result = $this->listeningSessions->coordinate($owner, $operation, $payload, $bound['capability'] ?? null);
            if (!$this->isCurrentConnection($fd, $generation)) {
                return;
            }
            if ($operation === 'endpoint' && isset($result['endpoint'])) {
                $this->playbackEndpoints[$fd] = ['incarnationId' => $result['endpoint']['incarnationId'], 'capability' => $result['endpoint']['capability']];
            }
            $endpoint = $this->playbackEndpoints[$fd] ?? null;
            $this->listeningSessions->bindPlayback($fd, $owner, $endpoint['incarnationId'] ?? null, $endpoint['capability'] ?? null);
            $this->pusher->pushToConnection($fd, ['type' => 'session.snapshot', 'data' => $result]);
        } catch (Throwable $error) {
            if (!$this->isCurrentConnection($fd, $generation)) {
                return;
            }
            $this->pusher->pushToConnection($fd, self::playbackError($error, $payload));
        }
    }

    /**
     * The `session.error` for a playback operation. A refusal keeps its message and carries its
     * code as `reason` when it names one; a failure says no more than that coordination failed.
     *
     * @param array<array-key, mixed> $payload
     * @return array{type: string, message: string, reason: string, requestId?: string}
     */
    private static function playbackError(Throwable $error, array $payload): array
    {
        if (!$error instanceof ConflictException && !$error instanceof InvalidInputException
            && !$error instanceof \DomainException && !$error instanceof InvalidArgumentException) {
            return self::errorFrame(WebSocketErrorReason::PlaybackFailed, 'Playback coordination failed.', $payload, 'session.error');
        }

        return self::errorFrame(
            self::conflictReason($error) ?? WebSocketErrorReason::PlaybackRefused,
            $error->getMessage(),
            $payload,
            'session.error',
        );
    }

    private function isCurrentConnection(int $fd, ?int $generation): bool
    {
        return $generation !== null && ($this->connectionGenerations[$fd] ?? null) === $generation;
    }

    /** @param array<string, mixed> $payload */
    private function companionControlAllowed(int $fd, string $userId, array $payload): bool
    {
        $bound = $this->playbackEndpoints[$fd] ?? null;
        if ($bound === null || ($payload['incarnationId'] ?? null) !== $bound['incarnationId']) {
            return false;
        }
        try {
            $snapshot = $this->listeningSessions->coordinate(
                Uuid::fromString($userId),
                'snapshot',
                ['incarnationId' => $bound['incarnationId']],
                $bound['capability'],
            );
        } catch (Throwable) {
            return false;
        }

        return ($snapshot['activeIncarnationId'] ?? null) === $bound['incarnationId'];
    }

    /**
     * Nobody sends to the socket from here on. The frames that wait are still handled when the client closed it, and
     * dropped when the server did; what they need stays until then.
     */
    public function onClose(int $fd): void
    {
        if ($this->registry->isEnded($fd)) {
            $this->closingFds[$fd] = true;
        }
        $this->registry->removeConnection($fd);
        $this->turns->run($fd, fn () => $this->close($fd));
    }

    private function close(int $fd): void
    {
        $userId = $this->fdUsers[$fd] ?? null;
        $this->liveSubscriptions->unsubscribe($fd);
        $this->discMenus->unwatch($fd);
        $this->listeningSessions->disconnectPlayback($fd);
        $this->registry->removeConnection($fd);
        unset($this->fdUsers[$fd], $this->authorities[$fd], $this->rateLimitWindows[$fd], $this->closingFds[$fd], $this->playbackEndpoints[$fd], $this->connectionGenerations[$fd], $this->companionIds[$fd]);

        $this->logger?->debug('WebSocket closed', ['fd' => $fd, 'userId' => $userId]);
    }

    /** @param array<array-key, mixed> $payload */
    private function handleTranscodePosition(int $fd, string $userId, array $payload): void
    {
        $sessionId = $payload['sessionId'] ?? null;
        $position = $payload['position'] ?? null;
        $action = $payload['action'] ?? 'seek';

        if (!is_string($sessionId) || $sessionId === '') {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'transcode.position requires a "sessionId" field', $payload);

            return;
        }

        try {
            $sessionPublicId = PublicId::fromString($sessionId);
        } catch (InvalidArgumentException) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'Invalid sessionId format', $payload);

            return;
        }

        try {
            $session = $this->identities->transcodeSessionId($sessionPublicId, Uuid::fromString($userId));
            if ($session === null) {
                throw new InvalidArgumentException('Session not found.');
            }
            $sessionUuid = $session;
        } catch (InvalidArgumentException) {
            $this->pushError($fd, WebSocketErrorReason::TranscodeSessionNotFound, 'Invalid sessionId format', $payload);

            return;
        } catch (Throwable) {
            $this->pushError($fd, WebSocketErrorReason::IdentityLookupUnavailable, 'Identity lookup unavailable', $payload);

            return;
        }

        $generation = $payload['generation'] ?? null;
        $revision = $payload['revision'] ?? null;
        if ((!is_int($position) && !is_float($position)) || !is_finite((float) $position) || $position < 0
            || !in_array($action, ['seek', 'pause', 'resume', 'progress'], true)) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'Position must be a nonnegative number and action must be seek, pause, resume, or progress.', $payload);

            return;
        }
        if ($action === 'seek' && array_key_exists('generation', $payload) && (!is_int($generation) || $generation < 1)) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'Seek generation must be a positive integer when provided.', $payload);

            return;
        }
        if ($action === 'progress' && (!is_int($generation) || $generation < 1 || !is_int($revision) || $revision < 1)) {
            $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'Progress requires the current positive generation and revision.', $payload);

            return;
        }
        $requestId = $payload['requestId'] ?? null;
        if (array_key_exists('requestId', $payload)) {
            try {
                if (!is_string($requestId)) {
                    throw new InvalidArgumentException('Invalid request identity.');
                }
                Uuid::fromString($requestId);
            } catch (InvalidArgumentException) {
                $this->pushError($fd, WebSocketErrorReason::InvalidMessage, 'Request identity must be a UUID when provided.', $payload);

                return;
            }
        }
        $position = (float) $position;

        try {
            $this->bus->dispatch(new UpdateTranscodePositionCommand(
                sessionId: $sessionUuid,
                position: $position,
                action: $action,
                requestId: $requestId,
                expectedGeneration: in_array($action, ['seek', 'progress'], true) ? $generation : null,
                expectedRevision: $action === 'progress' ? $revision : null,
            ));
        } catch (Throwable) {
            $this->pushError($fd, WebSocketErrorReason::TranscodePositionFailed, 'Failed to update transcode position', $payload);

            return;
        }

        $acknowledgement = [
            'type' => 'transcode.position_ack',
            'sessionId' => $sessionId,
            'position' => $position,
            'status' => 'processed',
        ];
        if ($requestId !== null) {
            $acknowledgement['requestId'] = $requestId;
        }
        $this->pusher->pushToConnection($fd, $acknowledgement);
    }
}

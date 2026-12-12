<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Swoole;

use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Infrastructure\Swoole\Control\ServerWorkers;
use Closure;

/**
 * Changes party rooms in the connection registry and pushes to them and to their members.
 * Its tables are shared by every worker, so the worker that runs the leave, the end or the
 * change of the party, or the reconciler in worker 0, reaches sockets other workers own
 * without fanning out.
 */
final readonly class SwooleLivePartyRooms implements LivePartyRoomsPortInterface
{
    public function __construct(
        private ServerWorkers $workers,
        private WebSocketConnectionRegistry $registry,
        private WebSocketPusher $pusher,
    ) {
    }

    public function removeMember(Uuid $sessionId, Uuid $userId, PublicId $sessionPublicId, PublicId $userPublicId): void
    {
        if (!$this->insideTheServer()) {
            return;
        }

        $room = WebSocketRooms::party($sessionId->toString());
        foreach ($this->registry->getUserConnectionFds($userId->toString()) as $fd) {
            $this->registry->leaveRoom($room, $fd);
        }

        $this->pusher->broadcast($room, [
            'type'      => 'party.member_event',
            'sessionId' => $sessionPublicId->toString(),
            'action'    => 'leave',
            'userId'    => $userPublicId->toString(),
        ]);
    }

    public function close(Uuid $sessionId): void
    {
        if (!$this->insideTheServer()) {
            return;
        }

        $room = WebSocketRooms::party($sessionId->toString());
        foreach ($this->registry->getRoomMembers($room) as $fd) {
            $this->registry->leaveRoom($room, $fd);
        }
    }

    public function broadcastState(Uuid $sessionId, Closure $state): void
    {
        if (!$this->insideTheServer()) {
            return;
        }

        $room = WebSocketRooms::party($sessionId->toString());
        if ($this->registry->getRoomMembers($room) === []) {
            return;
        }

        $this->pusher->broadcast($room, $state());
    }

    public function notify(Uuid $userId, PublicId $sessionPublicId, string $notice): void
    {
        if (!$this->insideTheServer()) {
            return;
        }

        $this->pusher->push($userId->toString(), [
            'type'      => 'party.notice',
            'sessionId' => $sessionPublicId->toString(),
            'notice'    => $notice,
        ]);
    }

    public function occupants(): array
    {
        if (!$this->insideTheServer()) {
            return [];
        }

        $occupants = [];
        foreach ($this->registry->getRoomMembersByPrefix(WebSocketRooms::PARTY_PREFIX) as $room => $fds) {
            $occupants[substr($room, strlen(WebSocketRooms::PARTY_PREFIX))] = $this->usersOf($fds);
        }

        return $occupants;
    }

    /**
     * The users the connections belong to, each once. A membership whose connection is gone
     * names nobody.
     *
     * @param list<int> $fds
     *
     * @return list<Uuid>
     */
    private function usersOf(array $fds): array
    {
        $users = [];
        foreach ($fds as $fd) {
            $userId = $this->registry->getConnection($fd)['user_id'] ?? null;
            if ($userId !== null) {
                $users[$userId] ??= Uuid::fromString($userId);
            }
        }

        return array_values($users);
    }

    /**
     * A console process, Messenger worker or test kernel builds its own empty tables
     * and has no server to push through, so there is nothing to change there.
     */
    private function insideTheServer(): bool
    {
        return $this->workers->currentHttpWorkerId() !== null;
    }
}

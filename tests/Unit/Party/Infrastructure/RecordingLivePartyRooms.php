<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Infrastructure;

use App\Shared\Application\Port\LivePartyRoomsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Closure;

/**
 * Live party rooms that record every call in order, as plain strings and arrays, and build a
 * broadcast state as a room with sockets would, for one user in the room.
 */
final class RecordingLivePartyRooms implements LivePartyRoomsPortInterface
{
    /** @var list<list<mixed>> each call: the method name, then its arguments */
    public array $calls = [];

    /**
     * @param array<string, list<Uuid>> $occupants what occupants() answers
     * @param Uuid                      $recipient the user in the room a broadcast state is built for
     */
    public function __construct(
        public array $occupants = [],
        public Uuid $recipient = new Uuid(),
    ) {
    }

    public function removeMember(Uuid $sessionId, Uuid $userId, PublicId $sessionPublicId, PublicId $userPublicId, ?string $reason): void
    {
        $this->calls[] = ['removeMember', $sessionId->toString(), $userId->toString(), $sessionPublicId->toString(), $userPublicId->toString(), $reason];
    }

    public function close(Uuid $sessionId): void
    {
        $this->calls[] = ['close', $sessionId->toString()];
    }

    public function broadcastState(Uuid $sessionId, Closure $state): void
    {
        $this->calls[] = ['broadcastState', $sessionId->toString(), $state()($this->recipient)];
    }

    public function notify(Uuid $userId, PublicId $sessionPublicId, string $notice): void
    {
        $this->calls[] = ['notify', $userId->toString(), $sessionPublicId->toString(), $notice];
    }

    public function notifyOutsideRoom(Uuid $sessionId, Uuid $userId, PublicId $sessionPublicId, string $notice): void
    {
        $this->calls[] = ['notifyOutsideRoom', $sessionId->toString(), $userId->toString(), $sessionPublicId->toString(), $notice];
    }

    public function occupants(): array
    {
        return $this->occupants;
    }

    /**
     * @return list<list<mixed>> the calls of the methods, in order
     */
    public function callsOf(string ...$methods): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => in_array($call[0], $methods, true)));
    }
}

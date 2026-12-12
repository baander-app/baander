<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A pending request of a user without an invitation to join a party.
 *
 * Only pending requests exist: settling one deletes it, so a user holds at most one per party.
 */
final class PartyJoinRequest
{
    private function __construct(
        private PartyJoinRequestState $state,
    ) {
    }

    public static function ask(Uuid $userId, Uuid $sessionId): self
    {
        return new self(new PartyJoinRequestState(
            id: new Uuid(),
            userId: $userId,
            sessionId: $sessionId,
            createdAt: new DateTimeImmutable(),
        ));
    }

    /**
     * Reconstitute a PartyJoinRequest from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(PartyJoinRequestState $state): self
    {
        return new self($state);
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getUserId(): Uuid
    {
        return $this->state->userId;
    }

    public function getSessionId(): Uuid
    {
        return $this->state->sessionId;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getState(): PartyJoinRequestState
    {
        return $this->state;
    }
}

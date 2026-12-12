<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A request of a user without an invitation to join a party.
 *
 * Settling a request deletes it, so a user holds at most one per party. A request is pending for
 * fifteen minutes after it was made, on the database clock; after that it has lapsed and the
 * user may ask again.
 */
final class PartyJoinRequest
{
    /** How long a request waits for the host's answer. */
    public const int LAPSE_SECONDS = 900;

    private function __construct(
        private PartyJoinRequestState $state,
    ) {
    }

    public static function ask(Uuid $userId, Uuid $sessionId, DateTimeImmutable $at): self
    {
        return new self(new PartyJoinRequestState(
            id: new Uuid(),
            userId: $userId,
            sessionId: $sessionId,
            createdAt: $at,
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

    public function lapsesAt(): DateTimeImmutable
    {
        return $this->state->createdAt->modify('+' . self::LAPSE_SECONDS . ' seconds');
    }

    public function isPendingAt(DateTimeImmutable $at): bool
    {
        return $this->lapsesAt() > $at;
    }

    public function getState(): PartyJoinRequestState
    {
        return $this->state;
    }
}

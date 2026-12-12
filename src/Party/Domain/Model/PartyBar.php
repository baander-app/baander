<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\BarSource;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Keeps one user from joining or asking to join one party, after a decline or a removal.
 *
 * A user holds at most one bar per party. It lasts until it is lifted or its party or user is deleted.
 */
final class PartyBar
{
    private function __construct(
        private PartyBarState $state,
    ) {
    }

    public static function impose(Uuid $userId, Uuid $sessionId, BarSource $source, ?DateTimeImmutable $at = null): self
    {
        return new self(new PartyBarState(
            id: new Uuid(),
            userId: $userId,
            sessionId: $sessionId,
            source: $source,
            createdAt: $at ?? new DateTimeImmutable(),
        ));
    }

    /** Whether a host's invitation by name lifts the bar: a host's decline or removal, not an administrator's removal. */
    public function isLiftedByHostInvitation(): bool
    {
        return $this->state->source !== BarSource::RemovedByAdministrator;
    }

    /**
     * Reconstitute a PartyBar from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(PartyBarState $state): self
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

    public function getSource(): BarSource
    {
        return $this->state->source;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getState(): PartyBarState
    {
        return $this->state;
    }
}

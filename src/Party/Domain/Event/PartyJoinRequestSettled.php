<?php

declare(strict_types=1);

namespace App\Party\Domain\Event;

use App\Party\Domain\ValueObject\JoinRequestOutcome;
use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/** A pending request to join a party was admitted, declined or withdrawn; it leaves after the commit. */
final readonly class PartyJoinRequestSettled extends AbstractDomainEvent
{
    public function __construct(
        private Uuid $sessionId,
        private Uuid $userId,
        private JoinRequestOutcome $outcome,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new self(
            Uuid::fromString($payload['session_id']),
            Uuid::fromString($payload['user_id']),
            JoinRequestOutcome::from($payload['outcome']),
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /**
     * @return array{session_id: string, user_id: string, outcome: string, occurred_at: string}
     */
    public function toPayload(): array
    {
        return [
            'session_id' => $this->sessionId->toString(),
            'user_id' => $this->userId->toString(),
            'outcome' => $this->outcome->value,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    public function eventName(): string
    {
        return 'party.join_request_settled';
    }

    public function getSessionId(): Uuid
    {
        return $this->sessionId;
    }

    /** The user who asked to join. */
    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getOutcome(): JoinRequestOutcome
    {
        return $this->outcome;
    }
}

<?php

declare(strict_types=1);

namespace App\Party\Domain\Event;

use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class PartySessionCreated extends AbstractDomainEvent
{
    public function __construct(
        private readonly Uuid $sessionId,
        private readonly Uuid $hostUserId,
        private readonly PartyKind $kind,
        private readonly int $maxMembers,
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
            Uuid::fromString($payload['host_user_id']),
            PartyKind::from($payload['kind']),
            (int) $payload['max_members'],
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /**
     * @return array{session_id: string, host_user_id: string, kind: string, max_members: int, occurred_at: string}
     */
    public function toPayload(): array
    {
        return [
            'session_id' => $this->sessionId->toString(),
            'host_user_id' => $this->hostUserId->toString(),
            'kind' => $this->kind->value,
            'max_members' => $this->maxMembers,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    public function eventName(): string
    {
        return 'party.session_created';
    }

    public function getSessionId(): Uuid
    {
        return $this->sessionId;
    }

    public function getHostUserId(): Uuid
    {
        return $this->hostUserId;
    }

    public function getKind(): PartyKind
    {
        return $this->kind;
    }

    public function getMaxMembers(): int
    {
        return $this->maxMembers;
    }
}

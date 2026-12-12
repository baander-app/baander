<?php

declare(strict_types=1);

namespace App\Party\Domain\Event;

use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A party's host invited a user, by name or by admitting the user's request to join. It is
 * dispatched inside the transaction that stores the invitation, so the outbox holds it exactly
 * when the invitation commits, and the user's notification names the party by its public ID.
 */
final readonly class PartyInvitationIssued extends AbstractDomainEvent
{
    public function __construct(
        private Uuid $sessionId,
        private PublicId $sessionPublicId,
        private Uuid $userId,
        private PartyKind $kind,
        private ?string $hostName,
        private bool $admitted,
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
            PublicId::fromString($payload['party_id']),
            Uuid::fromString($payload['user_id']),
            PartyKind::from($payload['kind']),
            $payload['host_name'],
            $payload['admitted'],
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /**
     * @return array{session_id: string, party_id: string, user_id: string, kind: string, host_name: ?string, admitted: bool, occurred_at: string}
     */
    public function toPayload(): array
    {
        return [
            'session_id' => $this->sessionId->toString(),
            'party_id' => $this->sessionPublicId->toString(),
            'user_id' => $this->userId->toString(),
            'kind' => $this->kind->value,
            'host_name' => $this->hostName,
            'admitted' => $this->admitted,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    public function eventName(): string
    {
        return 'party.invited';
    }

    public function getSessionId(): Uuid
    {
        return $this->sessionId;
    }

    public function getSessionPublicId(): PublicId
    {
        return $this->sessionPublicId;
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getKind(): PartyKind
    {
        return $this->kind;
    }

    /** The host's name when they invited; null once their account was gone. */
    public function getHostName(): ?string
    {
        return $this->hostName;
    }

    /** Whether the invitation answered the user's request to join. */
    public function isAdmission(): bool
    {
        return $this->admitted;
    }
}

<?php

declare(strict_types=1);

namespace App\Auth\Domain\Event;

use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Event\DomainEventInterface;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final readonly class PasswordChanged extends AbstractDomainEvent
{
    public function __construct(
        private readonly Uuid $userId,
        /** Null for a guest account whose address is not verified yet. */
        private readonly ?Email $email,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): static
    {
        return new self(
            Uuid::fromString($payload['user_id']),
            $payload['email'] === null ? null : Email::fromString($payload['email']),
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'user_id' => $this->userId->toString(),
            'email' => $this->email?->toString(),
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    public function eventName(): string
    {
        return 'user.password_changed';
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getEmail(): ?Email
    {
        return $this->email;
    }
}

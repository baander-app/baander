<?php

declare(strict_types=1);

namespace App\Party\Domain\Event;

use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A turn on the party changed what its members see, and the party's revision advanced to
 * $revision. Carries the timeline as it stood at the end of the turn, on the database clock.
 */
final readonly class PartyTimelineChanged extends AbstractDomainEvent
{
    public function __construct(
        private Uuid $sessionId,
        private PublicId $sessionPublicId,
        private int $revision,
        private PlaybackState $playbackState,
        private float $position,
        private float $anchorPosition,
        private DateTimeImmutable $observedAt,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    /** The party as it stands at the instant the turn read from the database clock. */
    public static function of(SyncedPartySession $session, DateTimeImmutable $observedAt): self
    {
        return new self(
            sessionId: $session->getId(),
            sessionPublicId: $session->getPublicId(),
            revision: $session->getRevision(),
            playbackState: $session->getPlaybackState(),
            position: $session->positionAt($observedAt),
            anchorPosition: $session->getAnchorPosition(),
            observedAt: $observedAt,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new self(
            Uuid::fromString($payload['session_id']),
            PublicId::fromString($payload['session_public_id']),
            (int) $payload['revision'],
            PlaybackState::from($payload['playback_state']),
            (float) $payload['position'],
            (float) $payload['anchor_position'],
            new DateTimeImmutable($payload['observed_at']),
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /**
     * @return array{session_id: string, session_public_id: string, revision: int, playback_state: string, position: float, anchor_position: float, observed_at: string, occurred_at: string}
     */
    public function toPayload(): array
    {
        return [
            'session_id' => $this->sessionId->toString(),
            'session_public_id' => $this->sessionPublicId->toString(),
            'revision' => $this->revision,
            'playback_state' => $this->playbackState->value,
            'position' => $this->position,
            'anchor_position' => $this->anchorPosition,
            'observed_at' => $this->observedAt->format('Y-m-d\TH:i:s.uP'),
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    public function eventName(): string
    {
        return 'party.timeline_changed';
    }

    public function getSessionId(): Uuid
    {
        return $this->sessionId;
    }

    public function getSessionPublicId(): PublicId
    {
        return $this->sessionPublicId;
    }

    public function getRevision(): int
    {
        return $this->revision;
    }

    public function getPlaybackState(): PlaybackState
    {
        return $this->playbackState;
    }

    /** The position at the observed instant. */
    public function getPosition(): float
    {
        return $this->position;
    }

    public function getAnchorPosition(): float
    {
        return $this->anchorPosition;
    }

    public function getObservedAt(): DateTimeImmutable
    {
        return $this->observedAt;
    }
}

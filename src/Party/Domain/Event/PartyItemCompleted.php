<?php

declare(strict_types=1);

namespace App\Party\Domain\Event;

use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A party played its current item to its end while these members followed it: live, neither
 * stepped out nor away. It names the item's video or its song, and occurred at the instant the
 * item ended on the party's timeline, on the database clock.
 */
final readonly class PartyItemCompleted extends AbstractDomainEvent
{
    /** @param list<Uuid> $followerIds */
    public function __construct(
        private Uuid $sessionId,
        private Uuid $itemId,
        private ?Uuid $videoId,
        private ?Uuid $songId,
        private array $followerIds,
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
            Uuid::fromString($payload['item_id']),
            $payload['video_id'] === null ? null : Uuid::fromString($payload['video_id']),
            $payload['song_id'] === null ? null : Uuid::fromString($payload['song_id']),
            array_map(Uuid::fromString(...), $payload['follower_ids']),
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /**
     * @return array{session_id: string, item_id: string, video_id: ?string, song_id: ?string, follower_ids: list<string>, occurred_at: string}
     */
    public function toPayload(): array
    {
        return [
            'session_id' => $this->sessionId->toString(),
            'item_id' => $this->itemId->toString(),
            'video_id' => $this->videoId?->toString(),
            'song_id' => $this->songId?->toString(),
            'follower_ids' => array_map(static fn (Uuid $id): string => $id->toString(), $this->followerIds),
            'occurred_at' => $this->occurredAt->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    public function eventName(): string
    {
        return 'party.item_completed';
    }

    public function getSessionId(): Uuid
    {
        return $this->sessionId;
    }

    public function getItemId(): Uuid
    {
        return $this->itemId;
    }

    /** The video a watch party played; null for a jam's song. */
    public function getVideoId(): ?Uuid
    {
        return $this->videoId;
    }

    /** The song a jam played; null for a watch party's video. */
    public function getSongId(): ?Uuid
    {
        return $this->songId;
    }

    /** @return list<Uuid> the users following the party when the item ended */
    public function getFollowerIds(): array
    {
        return $this->followerIds;
    }
}

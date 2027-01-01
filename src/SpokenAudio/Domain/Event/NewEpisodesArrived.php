<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Event;

use App\Shared\Domain\Event\AbstractDomainEvent;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A show got episodes that are newer than all it had, and a member wants to be told. It is dispatched inside the
 * transaction that files them, once for each such member. The titles hold no address of a feed.
 */
final readonly class NewEpisodesArrived extends AbstractDomainEvent
{
    /** @param int $count how many episodes, of which the newest one is named */
    public function __construct(
        private Uuid $userId,
        private PublicId $show,
        private string $showTitle,
        private PublicId $episode,
        private string $episodeTitle,
        private int $count,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): static
    {
        return new self(
            Uuid::fromString($payload['user_id']),
            PublicId::fromString($payload['show_id']),
            $payload['show_title'],
            PublicId::fromString($payload['episode_id']),
            $payload['episode_title'],
            $payload['count'],
            new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /** @return array{user_id: string, show_id: string, show_title: string, episode_id: string, episode_title: string, count: int, occurred_at: string} */
    public function toPayload(): array
    {
        return [
            'user_id' => $this->userId->toString(),
            'show_id' => $this->show->toString(),
            'show_title' => $this->showTitle,
            'episode_id' => $this->episode->toString(),
            'episode_title' => $this->episodeTitle,
            'count' => $this->count,
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }

    public function eventName(): string
    {
        return 'podcast.new_episodes';
    }
}

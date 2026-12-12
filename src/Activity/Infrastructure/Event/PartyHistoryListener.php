<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Event;

use App\Activity\Application\Command\RecordPartyHistoryCommand;
use App\Party\Domain\Event\PartyItemCompleted;
use App\Shared\Infrastructure\Event\ReplayListenerProviderInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Records a party item's completion in its followers' history inside the outbox replay
 * transaction, which commits the history with the replay receipt: a completion the relay
 * delivers again finds its receipt and writes nothing twice.
 */
final readonly class PartyHistoryListener implements ReplayListenerProviderInterface
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {}

    public function replayListeners(): iterable
    {
        yield [PartyItemCompleted::class, $this];
    }

    public function __invoke(PartyItemCompleted $event): void
    {
        $this->bus->dispatch(new RecordPartyHistoryCommand(
            memberIds: $event->getFollowerIds(),
            videoId: $event->getVideoId(),
            songId: $event->getSongId(),
            endedAt: $event->occurredAt(),
        ));
    }
}

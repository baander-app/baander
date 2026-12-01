<?php

declare(strict_types=1);

namespace App\Library\Infrastructure\Messaging;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Domain\Event\LibraryDiscBackupObserved;
use App\Shared\Domain\Event\DomainEventInterface;
use App\Shared\Domain\Event\Outbox\OutboxEventDispatcherInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/** Relays a committed disc backup observation to Catalog over the asynchronous transport. */
final readonly class LibraryDiscBackupOutboxEventDispatcher implements OutboxEventDispatcherInterface
{
    public function __construct(
        private OutboxEventDispatcherInterface $inner,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function dispatch(DomainEventInterface $event, int $outboxId): void
    {
        if (!$event instanceof LibraryDiscBackupObserved) {
            $this->inner->dispatch($event, $outboxId);
            return;
        }

        $this->messageBus->dispatch(new DiscBackupObserved(
            Uuid::fromString($event->backupId),
            Uuid::fromString($event->libraryId),
            $event->relativePath,
            DiscCandidateKind::from($event->kind),
            $event->present,
            $event->metadata,
        ), [new TransportNamesStamp(['async'])]);
    }
}

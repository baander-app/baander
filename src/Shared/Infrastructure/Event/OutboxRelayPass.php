<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Event;

use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;

/** One outbox relay pass: a batch of committed domain events, then a batch of notification delivery intents. */
final readonly class OutboxRelayPass
{
    public function __construct(
        private RelayOutboxHandler $events,
        private RelayNotificationDeliveriesHandler $deliveries,
        private ManagerRegistry $doctrine,
        private LoggerInterface $logger,
    ) {
    }

    public function run(int $batchSize): OutboxRelayPassResult
    {
        $failed = false;
        $full = false;
        // A poison event must not prevent already committed intents from being sent.
        foreach ([fn (): int => ($this->events)(new RelayOutboxCommand($batchSize)), fn (): int => ($this->deliveries)($batchSize)] as $relay) {
            try {
                $full = $relay() === $batchSize || $full;
            } catch (\Throwable $error) {
                $failed = true;
                $this->logger->error('Outbox batch failed; eligible records remain retryable.', ['exception' => $error]);
            }
        }
        $this->doctrine->getManager()->clear();

        return new OutboxRelayPassResult($failed, $full);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Notification\Application\DTO\SendPushCommand;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Infrastructure\Messaging\NotificationDeliveryIntentResolver;
use App\Shared\Domain\Event\Outbox\OutboxEventDispatcherInterface;
use App\Shared\Domain\Event\Outbox\OutboxRepository;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Event\NotificationDeliveryRepository;
use App\Shared\Infrastructure\Event\OutboxRelayPass;
use App\Shared\Infrastructure\Event\RelayNotificationDeliveriesHandler;
use App\Tests\Fixtures\Messaging\MessageCodecFactory;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** An outbox relay pass over a stubbed connection, for tests that need the outbox relay to have work or none. */
trait OutboxRelayPassFixture
{
    /**
     * The pass finds no domain events, and one notification delivery intent per batch while
     * `$waiting` says one is waiting, which it relays.
     *
     * @param Closure():bool $waiting
     * @param Closure(string, array<array-key, mixed>):void|null $query sees every statement the pass sends
     */
    private function outboxRelayPass(Closure $waiting, ?Closure $query = null, ?LoggerInterface $logger = null): OutboxRelayPass
    {
        $codec = MessageCodecFactory::create();
        $row = [
            'id' => 7,
            'channel' => 'push',
            'notification_id' => 'notification-1',
            'payload' => $codec->encode(new SendPushCommand(Uuid::v4(), NotificationCategory::Security, 'title', 'body', 'notification-1')),
            'attempts' => 0,
            'lease_token' => 'lease',
        ];
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(function (string $sql, array $parameters) use ($waiting, $query, $row): Result {
            $query?->__invoke($sql, $parameters);
            $result = $this->createStub(Result::class);
            $delivery = str_contains($sql, 'domain_event_outbox_delivery');
            $result->method('fetchAllAssociative')->willReturn($delivery && $waiting() ? [$row] : []);

            return $result;
        });
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters) use ($query): int {
            $query?->__invoke($sql, $parameters);

            return 1;
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($this->createStub(ObjectManager::class));

        return new OutboxRelayPass(
            new RelayOutboxHandler(new OutboxRepository($connection), $this->createStub(OutboxEventDispatcherInterface::class), new NullLogger()),
            new RelayNotificationDeliveriesHandler(new NotificationDeliveryRepository($connection), $bus, $codec, new NullLogger(), new NotificationDeliveryIntentResolver()),
            $registry,
            $logger ?? new NullLogger(),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Shared;

use App\Auth\Domain\Event\UserRegistered;
use App\Notification\Application\DTO\SendPushCommand;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Infrastructure\Messaging\NotificationDeliveryIntentResolver;
use App\Shared\Domain\Event\Outbox\OutboxEventDispatcherInterface;
use App\Shared\Domain\Event\Outbox\OutboxRepository;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\PublicId;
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
     * The pass finds one notification delivery intent per batch while `$waiting` says one is
     * waiting, and one domain event per batch while `$eventWaiting` does; it relays each.
     *
     * @param Closure():bool $waiting
     * @param Closure(string, array<array-key, mixed>):void|null $query sees every statement the pass sends
     * @param Closure():bool|null $eventWaiting no domain event is ever waiting when null
     */
    private function outboxRelayPass(Closure $waiting, ?Closure $query = null, ?LoggerInterface $logger = null, ?Closure $eventWaiting = null): OutboxRelayPass
    {
        $codec = MessageCodecFactory::create();
        $event = new UserRegistered(Uuid::v4(), PublicId::fromString(str_repeat('a', 21)), Email::fromString('user@baander.app'), 'User');
        $eventRow = [
            'id' => 3,
            'event_class' => UserRegistered::class,
            'event_name' => $event->eventName(),
            'payload' => json_encode($event->toPayload(), JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'lease_token' => 'lease',
        ];
        $row = [
            'id' => 7,
            'channel' => 'push',
            'notification_id' => 'notification-1',
            'payload' => $codec->encode(new SendPushCommand(Uuid::v4(), NotificationCategory::Security, 'title', 'body', 'notification-1')),
            'attempts' => 0,
            'lease_token' => 'lease',
        ];
        $connection = $this->createStub(Connection::class);
        $connection->method('executeQuery')->willReturnCallback(function (string $sql, array $parameters) use ($waiting, $query, $row, $eventWaiting, $eventRow): Result {
            $query?->__invoke($sql, $parameters);
            $result = $this->createStub(Result::class);
            $rows = match (true) {
                str_contains($sql, 'domain_event_outbox_delivery') => $waiting() ? [$row] : [],
                str_contains($sql, 'domain_event_outbox AS outbox') => $eventWaiting?->__invoke() === true ? [$eventRow] : [],
                default => [],
            };
            $result->method('fetchAllAssociative')->willReturn($rows);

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

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Infrastructure\Event;

use App\Shared\Infrastructure\Event\OutboxRelayLoop;
use App\Tests\Fixtures\Shared\OutboxRelayPassFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OutboxRelayLoopTest extends TestCase
{
    use OutboxRelayPassFixture;

    public function testAnOutboxRelayStepRelaysOneRecordOfEachKindAndIsDueAgainAtOnceWhileWorkIsLeft(): void
    {
        $now = 10.0;
        $limits = [];
        $pass = $this->outboxRelayPass(static fn (): bool => true, static function (string $sql, array $parameters) use (&$limits): void {
            if (array_key_exists('limit', $parameters)) {
                $limits[] = $parameters['limit'];
            }
        });
        $loop = new OutboxRelayLoop($pass, static function () use (&$now): float {
            return $now;
        });

        self::assertSame(10.0, $loop->step(static fn (): bool => false));
        self::assertSame([1, 1], $limits, 'One domain event and one delivery intent per pass.');
    }

    public function testAFullDomainEventBatchAloneMakesTheOutboxRelayStepDueAgainAtOnce(): void
    {
        $now = 10.0;
        $relayedEvents = 0;
        $pass = $this->outboxRelayPass(
            static fn (): bool => false,
            static function (string $sql) use (&$relayedEvents): void {
                $relayedEvents += str_contains($sql, 'UPDATE domain_event_outbox SET relayed_at') ? 1 : 0;
            },
            eventWaiting: static fn (): bool => true,
        );
        $loop = new OutboxRelayLoop($pass, static function () use (&$now): float {
            return $now;
        });

        self::assertSame(10.0, $loop->step(static fn (): bool => false));
        self::assertSame(1, $relayedEvents, 'The pass relayed the waiting domain event; no delivery intent was waiting.');
    }

    public function testAnIdleOutboxRelayStepIsDueASecondLater(): void
    {
        $now = 10.0;
        $loop = new OutboxRelayLoop($this->outboxRelayPass(static fn (): bool => false), static function () use (&$now): float {
            return $now;
        });

        self::assertSame(11.0, $loop->step(static fn (): bool => false));
    }

    public function testAFailedOutboxRelayBatchIsLoggedStillSendsDeliveryIntentsAndWaitsASecond(): void
    {
        $now = 10.0;
        $deliveryFetches = 0;
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('Outbox batch failed; eligible records remain retryable.');
        $pass = $this->outboxRelayPass(static fn (): bool => false, static function (string $sql) use (&$deliveryFetches): void {
            if (str_contains($sql, 'domain_event_outbox AS outbox')) {
                throw new \RuntimeException('Fixture outbox unavailable.');
            }
            if (str_contains($sql, 'domain_event_outbox_delivery AS delivery')) {
                ++$deliveryFetches;
            }
        }, $logger);
        $loop = new OutboxRelayLoop($pass, static function () use (&$now): float {
            return $now;
        });

        self::assertSame(11.0, $loop->step(static fn (): bool => false));
        self::assertSame(1, $deliveryFetches);
    }
}

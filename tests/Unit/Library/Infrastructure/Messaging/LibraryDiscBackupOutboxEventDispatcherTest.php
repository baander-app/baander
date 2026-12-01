<?php

declare(strict_types=1);

namespace App\Tests\Unit\Library\Infrastructure\Messaging;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Domain\Event\LibraryDiscBackupObserved;
use App\Library\Domain\Event\LibraryScanCompleted;
use App\Library\Infrastructure\Messaging\LibraryDiscBackupOutboxEventDispatcher;
use App\Shared\Domain\Event\Outbox\OutboxEventDispatcherInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

final class LibraryDiscBackupOutboxEventDispatcherTest extends TestCase
{
    public function testPublishesTheObservationExplicitlyToAsync(): void
    {
        $metadata = ['format' => 'bluray', 'titles' => [
            ['key' => 'bluray:playlist:00800', 'number' => 800, 'duration' => 5400.0, 'chapters' => []],
        ]];
        $event = new LibraryDiscBackupObserved(
            '0199fba0-7c00-7000-8000-000000000002',
            '0199fba0-7c00-7000-8000-000000000001',
            'Heat (1995)/BDMV',
            'bluray_folder',
            true,
            $metadata,
        );
        $inner = $this->createMock(OutboxEventDispatcherInterface::class);
        $inner->expects($this->never())->method('dispatch');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->once())->method('dispatch')->willReturnCallback(static function (object $message, array $stamps) use ($metadata): Envelope {
            self::assertEquals(new DiscBackupObserved(
                Uuid::fromString('0199fba0-7c00-7000-8000-000000000002'),
                Uuid::fromString('0199fba0-7c00-7000-8000-000000000001'),
                'Heat (1995)/BDMV',
                DiscCandidateKind::BlurayFolder,
                true,
                $metadata,
            ), $message);
            self::assertEquals([new TransportNamesStamp(['async'])], $stamps);

            return new Envelope($message, $stamps);
        });

        new LibraryDiscBackupOutboxEventDispatcher($inner, $bus)->dispatch($event, 71);
    }

    public function testDelegatesOtherEventsWithTheirOutboxIdentity(): void
    {
        $event = new LibraryScanCompleted(new Uuid(), 2, 2);
        $inner = $this->createMock(OutboxEventDispatcherInterface::class);
        $inner->expects($this->once())->method('dispatch')->with($this->identicalTo($event), 71);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects($this->never())->method('dispatch');

        new LibraryDiscBackupOutboxEventDispatcher($inner, $bus)->dispatch($event, 71);
    }
}
